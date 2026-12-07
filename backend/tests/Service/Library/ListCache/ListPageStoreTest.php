<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListPageStore;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class ListPageStoreTest extends TestCase
{
    private const string PREFIX = 'list-cache-test:';
    private const string VIEW_KEY = 'all';
    private const string PAGE_KEY = 'all|desc';

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-07T10:00:00Z');
        $url = (string) getenv('REDIS_URL');
        if ('' === $url) {
            return;
        }

        $connection = (new RedisConnectionFactory($url))->buildConnection();
        $keys = $connection->keys(self::PREFIX . '*');
        if (\is_array($keys) && [] !== $keys) {
            $connection->del($keys);
        }
    }

    public function testSavesAndFindsAPage(): void
    {
        $store = $this->requireStore();

        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertTrue($store->savePageIfGeneration(1, self::PAGE_KEY, '{"items":[]}', $store->readGeneration(1)));
        self::assertSame('{"items":[]}', $store->findPage(1, self::PAGE_KEY));
    }

    public function testStaleGenerationIsNotSaved(): void
    {
        $store = $this->requireStore();
        $generation = $store->readGeneration(1);

        $store->evictUser(1);

        self::assertFalse($store->savePageIfGeneration(1, self::PAGE_KEY, '{}', $generation));
        self::assertNull($store->findPage(1, self::PAGE_KEY));
    }

    public function testPatchBumpsGenerationAndRewritesPages(): void
    {
        $store = $this->requireStore();
        $generation = $store->readGeneration(1);
        $store->savePageIfGeneration(1, 'all|desc', 'one', $generation);
        $store->savePageIfGeneration(1, 'unread|desc', 'two', $generation);

        $store->patchPages(
            1,
            static fn (string $pageKey, string $json): ?string => 'unread|desc' === $pageKey ? null : $json . '!',
        );

        self::assertSame($generation + 1, $store->readGeneration(1));
        self::assertSame('one!', $store->findPage(1, 'all|desc'));
        self::assertNull($store->findPage(1, 'unread|desc'));
        self::assertFalse($store->savePageIfGeneration(1, 'all|desc', 'late', $generation));
    }

    public function testEvictUserLeavesOtherUsers(): void
    {
        $store = $this->requireStore();
        $store->savePageIfGeneration(1, self::PAGE_KEY, 'mine', $store->readGeneration(1));
        $store->savePageIfGeneration(2, self::PAGE_KEY, 'theirs', $store->readGeneration(2));

        $store->evictUser(1);

        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertSame('theirs', $store->findPage(2, self::PAGE_KEY));
    }

    public function testRecordOpenIsNewOnlyOnce(): void
    {
        $store = $this->requireStore();

        self::assertTrue($store->recordOpen(1, self::VIEW_KEY));
        self::assertFalse($store->recordOpen(1, self::VIEW_KEY));
        self::assertSame([self::VIEW_KEY], $store->findOpenedViewKeys(1));
        self::assertSame([1], $store->findUsersWithOpens());
    }

    public function testOldOpensAndTheirPagesAreDropped(): void
    {
        $store = $this->requireStore();
        $store->recordOpen(1, self::VIEW_KEY);
        $store->savePageIfGeneration(1, 'all|desc', 'page', $store->readGeneration(1));
        $store->savePageIfGeneration(1, 'all|asc', 'page', $store->readGeneration(1));
        $this->clock->modify('+15 days');
        $store->recordOpen(1, 'unread');

        self::assertSame(['unread'], $store->findOpenedViewKeys(1));
        self::assertNull($store->findPage(1, 'all|desc'));
        self::assertNull($store->findPage(1, 'all|asc'));
        self::assertSame([1], $store->findUsersWithOpens());
    }

    public function testUsersWithOnlyOldOpensAreTrimmed(): void
    {
        $store = $this->requireStore();
        $store->recordOpen(1, self::VIEW_KEY);
        $this->clock->modify('+15 days');

        self::assertSame([], $store->findUsersWithOpens());
    }

    public function testDirtyUsersAreTakenOnce(): void
    {
        $store = $this->requireStore();
        $store->markUserDirty(1);
        $store->markUserDirty(1);
        $store->markUserDirty(2);

        $taken = $store->takeDirtyUsers(10);
        sort($taken);

        self::assertSame([1, 2], $taken);
        self::assertSame([], $store->takeDirtyUsers(10));
    }

    public function testContentFlagIsTakenOnce(): void
    {
        $store = $this->requireStore();

        self::assertFalse($store->takeContentChanged());
        $store->markContentChanged();
        self::assertTrue($store->takeContentChanged());
        self::assertFalse($store->takeContentChanged());
    }

    public function testFlushPagesKeepsOpens(): void
    {
        $store = $this->requireStore();
        $store->recordOpen(1, self::VIEW_KEY);
        $store->savePageIfGeneration(1, self::PAGE_KEY, 'page', $store->readGeneration(1));
        $store->savePageIfGeneration(2, self::PAGE_KEY, 'page', $store->readGeneration(2));

        $store->flushPages();

        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertNull($store->findPage(2, self::PAGE_KEY));
        self::assertSame([self::VIEW_KEY], $store->findOpenedViewKeys(1));
    }

    public function testUnconfiguredStoreIsUnavailableAndMisses(): void
    {
        $store = new ListPageStore(new RedisConnectionFactory(''), new NullLogger(), $this->clock, self::PREFIX);

        self::assertFalse($store->isAvailable());
        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertSame(0, $store->readGeneration(1));
        self::assertFalse($store->savePageIfGeneration(1, self::PAGE_KEY, '{}', 0));
        self::assertFalse($store->recordOpen(1, self::VIEW_KEY));
        self::assertSame([], $store->findOpenedViewKeys(1));
        self::assertSame([], $store->takeDirtyUsers(5));
        self::assertFalse($store->takeContentChanged());
    }

    public function testUnreachableRedisMissesAndTriesOnce(): void
    {
        $logger = new class extends AbstractLogger {
            public int $warnings = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ('warning' === $level) {
                    ++$this->warnings;
                }
            }
        };
        $factory = new RedisConnectionFactory('redis://127.0.0.1:1');
        $store = new ListPageStore($factory, $logger, $this->clock, self::PREFIX);

        self::assertTrue($store->isAvailable());
        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertSame(0, $store->readGeneration(1));
        self::assertFalse($store->isAvailable());
        self::assertSame(1, $logger->warnings);

        $store->reset();
        self::assertTrue($store->isAvailable());
    }

    private function requireStore(): ListPageStore
    {
        $url = (string) getenv('REDIS_URL');
        if ('' === $url) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the page store runs against Docker.');
        }

        return new ListPageStore(new RedisConnectionFactory($url), new NullLogger(), $this->clock, self::PREFIX);
    }
}
