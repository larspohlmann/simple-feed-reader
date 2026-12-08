<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use Symfony\Component\Clock\MockClock;

final class ListPageStoreTest extends RedisListCacheTestCase
{
    private const string PAGE_KEY = 'all|desc';

    public function testSavesAndFindsAPage(): void
    {
        $store = $this->buildStore();

        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertTrue($store->savePageIfGeneration(1, self::PAGE_KEY, '{"items":[]}', $store->readGeneration(1)));
        self::assertSame('{"items":[]}', $store->findPage(1, self::PAGE_KEY));
    }

    public function testStaleGenerationIsNotSaved(): void
    {
        $store = $this->buildStore();
        $generation = $store->readGeneration(1);

        $store->evictUser(1);

        self::assertFalse($store->savePageIfGeneration(1, self::PAGE_KEY, '{}', $generation));
        self::assertNull($store->findPage(1, self::PAGE_KEY));
    }

    public function testAStaleGenerationSavesNoCompanion(): void
    {
        $store = $this->buildStore();
        $generation = $store->readGeneration(1);
        $store->advanceGeneration(1);

        $store->savePageIfGeneration(1, self::PAGE_KEY, '{}', $generation);

        self::assertSame(0, $this->countExisting($this->formatBuiltKey(1, self::PAGE_KEY)));
    }

    public function testASavedPageReportsItsBuildTimeAsBothTimes(): void
    {
        $store = $this->buildStore(new MockClock('2026-12-08T08:41:00Z'));
        $store->savePageIfGeneration(1, self::PAGE_KEY, 'page', $store->readGeneration(1));

        $times = $store->findPageTimes(1, self::PAGE_KEY);

        self::assertNotNull($times);
        self::assertEquals(new \DateTimeImmutable('2026-12-08T08:41:00Z'), $times->builtAt);
        self::assertEquals(new \DateTimeImmutable('2026-12-08T08:41:00Z'), $times->writtenAt);
    }

    public function testAPatchKeepsTheBuildTimeAndMovesTheWriteTime(): void
    {
        $clock = new MockClock('2026-12-08T08:41:00Z');
        $store = $this->buildStore($clock);
        $store->savePageIfGeneration(1, self::PAGE_KEY, 'page', $store->readGeneration(1));
        $this->expireKeys(1, self::PAGE_KEY, 120);
        $clock->modify('+2 minutes');

        $store->patchPages(1, static fn (string $pageKey, string $json): string => $json . '!');
        $times = $store->findPageTimes(1, self::PAGE_KEY);

        self::assertNotNull($times);
        self::assertEquals(new \DateTimeImmutable('2026-12-08T08:41:00Z'), $times->builtAt);
        self::assertEquals(new \DateTimeImmutable('2026-12-08T08:43:00Z'), $times->writtenAt);
        self::assertSame(ListCacheConnection::TTL_SECONDS, $this->readTtl($this->formatBuiltKey(1, self::PAGE_KEY)));
    }

    public function testAPageWithoutACompanionHasNoBuildTime(): void
    {
        $store = $this->buildStore(new MockClock('2026-12-08T08:41:00Z'));
        $this->buildRedis()->set(
            $this->formatPageKey(1, self::PAGE_KEY),
            'page',
            ['EX' => ListCacheConnection::TTL_SECONDS],
        );

        $times = $store->findPageTimes(1, self::PAGE_KEY);

        self::assertNotNull($times);
        self::assertNull($times->builtAt);
        self::assertEquals(new \DateTimeImmutable('2026-12-08T08:41:00Z'), $times->writtenAt);
    }

    public function testAMissingPageHasNoTimes(): void
    {
        self::assertNull($this->buildStore()->findPageTimes(1, self::PAGE_KEY));
    }

    public function testEvictionViewDropsAndFlushRemoveTheCompanion(): void
    {
        $store = $this->buildStore();
        foreach (['evictUser', 'deleteViewPages', 'flushPages'] as $removal) {
            $store->savePageIfGeneration(1, 'all|desc', 'page', $store->readGeneration(1));
            self::assertSame(1, $this->countExisting($this->formatBuiltKey(1, 'all|desc')));

            match ($removal) {
                'evictUser' => $store->evictUser(1),
                'deleteViewPages' => $store->deleteViewPages(1, ['all']),
                'flushPages' => $store->flushPages(),
            };

            self::assertSame(0, $this->countExisting($this->formatBuiltKey(1, 'all|desc')), $removal);
        }
    }

    public function testAPatchThatDeletesAPageDeletesItsCompanion(): void
    {
        $store = $this->buildStore();
        $store->savePageIfGeneration(1, self::PAGE_KEY, 'page', $store->readGeneration(1));

        $store->patchPages(1, static fn (): ?string => null);

        self::assertSame(0, $this->countExisting($this->formatBuiltKey(1, self::PAGE_KEY)));
    }

    public function testAPatchThatLosesTheRaceDropsThePageAndItsCompanion(): void
    {
        $store = $this->buildStore();
        $store->savePageIfGeneration(1, self::PAGE_KEY, 'page', $store->readGeneration(1));

        $store->patchPages(1, function (string $pageKey, string $json): string {
            $this->buildRedis()->set($this->formatPageKey(1, $pageKey), 'written meanwhile');

            return $json . '!';
        });

        self::assertSame(0, $this->countExisting($this->formatPageKey(1, self::PAGE_KEY)));
        self::assertSame(0, $this->countExisting($this->formatBuiltKey(1, self::PAGE_KEY)));
    }

    public function testPatchBumpsGenerationAndRewritesPages(): void
    {
        $store = $this->buildStore();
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
        $store = $this->buildStore();
        $store->savePageIfGeneration(1, self::PAGE_KEY, 'mine', $store->readGeneration(1));
        $store->savePageIfGeneration(2, self::PAGE_KEY, 'theirs', $store->readGeneration(2));

        $store->evictUser(1);

        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertSame('theirs', $store->findPage(2, self::PAGE_KEY));
    }

    public function testDeleteViewPagesDropsBothOrdersOfTheGivenViewsOnly(): void
    {
        $store = $this->buildStore();
        $generation = $store->readGeneration(1);
        $store->savePageIfGeneration(1, 'all|desc', 'page', $generation);
        $store->savePageIfGeneration(1, 'all|asc', 'page', $generation);
        $store->savePageIfGeneration(1, 'tag|asc', 'page', $generation);
        $store->savePageIfGeneration(1, 'unread|desc', 'kept', $generation);

        $store->deleteViewPages(1, ['all', 'tag']);

        self::assertNull($store->findPage(1, 'all|desc'));
        self::assertNull($store->findPage(1, 'all|asc'));
        self::assertNull($store->findPage(1, 'tag|asc'));
        self::assertSame('kept', $store->findPage(1, 'unread|desc'));
    }

    public function testAFillThatReadTheGenerationBeforeItsViewWasDroppedIsNotSaved(): void
    {
        $store = $this->buildStore();
        $generation = $store->readGeneration(1);

        $store->deleteViewPages(1, ['all']);

        self::assertFalse($store->savePageIfGeneration(1, 'all|desc', 'late', $generation));
        self::assertNull($store->findPage(1, 'all|desc'));
    }

    public function testFlushPagesDropsEveryUsersPages(): void
    {
        $store = $this->buildStore();
        $store->savePageIfGeneration(1, self::PAGE_KEY, 'page', $store->readGeneration(1));
        $store->savePageIfGeneration(2, self::PAGE_KEY, 'page', $store->readGeneration(2));

        $store->flushPages();

        self::assertNull($store->findPage(1, self::PAGE_KEY));
        self::assertNull($store->findPage(2, self::PAGE_KEY));
    }

    public function testAdvanceGenerationReturnsTheRaisedGeneration(): void
    {
        $store = $this->buildStore();
        $generation = $store->readGeneration(1);

        self::assertSame($generation + 1, $store->advanceGeneration(1));
        self::assertSame($generation + 1, $store->readGeneration(1));
    }

    public function testEvictionAndPatchesFindPagesByScan(): void
    {
        $store = $this->buildStore();
        $generation = $store->readGeneration(1);
        $store->savePageIfGeneration(1, 'all|desc', 'evicted', $generation);
        $store->savePageIfGeneration(1, 'unread|desc', 'patched', $generation);

        $store->patchPages(1, static fn (string $pageKey, string $json): string => $json . '!');
        self::assertSame('patched!', $store->findPage(1, 'unread|desc'));

        $store->evictUser(1);
        self::assertNull($store->findPage(1, 'all|desc'));
        self::assertNull($store->findPage(1, 'unread|desc'));
    }

    public function testAReleaseReadsNoPageAnotherReleaseStored(): void
    {
        $connection = $this->requireConnection();
        $older = self::buildListPageStore($connection, self::requireRedisUrl());
        $older->savePageIfGeneration(1, self::PAGE_KEY, 'old shape', $older->readGeneration(1));
        $newer = self::buildListPageStore($this->requireConnection('newer-release'), self::requireRedisUrl());

        self::assertNull($newer->findPage(1, self::PAGE_KEY));

        $newer->flushPages();
        self::assertNull($older->findPage(1, self::PAGE_KEY));
    }

    private function buildRedis(): \Redis
    {
        return new RedisConnectionFactory(self::requireRedisUrl())->buildConnection();
    }

    private function formatPageKey(int $userId, string $pageKey): string
    {
        return $this->prefix() . 'release:u:' . $userId . ':p:' . $pageKey;
    }

    private function formatBuiltKey(int $userId, string $pageKey): string
    {
        return $this->prefix() . 'release:u:' . $userId . ':b:' . $pageKey;
    }

    private function countExisting(string $key): int
    {
        return (int) $this->buildRedis()->exists($key);
    }

    private function readTtl(string $key): int
    {
        return (int) $this->buildRedis()->ttl($key);
    }

    private function expireKeys(int $userId, string $pageKey, int $seconds): void
    {
        $redis = $this->buildRedis();
        $redis->expire($this->formatPageKey($userId, $pageKey), ListCacheConnection::TTL_SECONDS - $seconds);
        $redis->expire($this->formatBuiltKey($userId, $pageKey), ListCacheConnection::TTL_SECONDS - $seconds);
    }
}
