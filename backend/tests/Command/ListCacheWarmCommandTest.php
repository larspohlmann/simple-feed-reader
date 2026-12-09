<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ListCacheWarmCommand;
use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Enum\ListOrder;
use App\Repository\EntryQuery;
use App\Repository\UserRepository;
use App\Service\Library\ListCache\ListCacheStores;
use App\Service\Library\ListCache\ListPageFiller;
use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\FakeEntryListPages;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\PointsRedisAtAClosedPort;
use App\Tests\Support\SeedsUsers;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ListCacheWarmCommandTest extends DbTestCase
{
    use ReadsListCacheServices;
    use SeedsUsers;
    use PointsRedisAtAClosedPort;
    use SwitchesListCache;

    private FakeEntryListPages $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pages = new FakeEntryListPages();
    }

    protected function tearDown(): void
    {
        $this->restoreRedisUrl();
        parent::tearDown();
    }

    public function testOffSucceedsAndSaysSo(): void
    {
        self::storeListCacheStore(ListCacheStore::Off);

        $tester = $this->runWarm();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('The list cache is off in the admin settings.', $tester->getDisplay());
        self::assertSame([], $this->pages->queries);
    }

    public function testAStoredRedisWithoutRedisSaysRedisIsNotConfigured(): void
    {
        if ('' !== (string) getenv('REDIS_URL')) {
            self::markTestSkipped('REDIS_URL is set on this leg, so Redis is configured.');
        }
        self::storeListCacheStore(ListCacheStore::Redis);

        $tester = $this->runWarm();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Redis is not configured, so the list cache is off.', $tester->getDisplay());
        self::assertSame([], $this->pages->queries);
    }

    public function testAnUnavailableStoreSucceedsWithWarning(): void
    {
        $this->pointRedisAtAClosedPort();
        self::ensureKernelShutdown();
        self::bootKernel();
        self::storeListCacheStore(ListCacheStore::Redis);

        $tester = $this->runWarm();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString(
            '[WARNING] The list cache was not warmed; lists are served from the database.',
            $tester->getDisplay(),
        );
        self::assertSame([], $this->pages->queries);
    }

    public function testWarmsEveryUserWithOpens(): void
    {
        self::switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $view = self::buildUnreadView();
        $firstUserId = $this->user('warm-first@example.com')->requireId();
        $secondUserId = $this->user('warm-second@example.com')->requireId();
        $this->opens()->recordOpen($firstUserId, $view->toKey());
        $this->opens()->recordOpen($secondUserId, $view->toKey());

        $tester = $this->runWarm();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Warmed the list cache for 2 users.', $tester->getDisplay());
        self::assertNotNull($this->store()->findPage($firstUserId, $view->formatPageKey(ListOrder::NewestFirst)));
        self::assertNotNull($this->store()->findPage($secondUserId, $view->formatPageKey(ListOrder::OldestFirst)));
    }

    public function testOneWarmedUserIsNamedInTheSingular(): void
    {
        self::switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $userId = $this->user('warm-single@example.com')->requireId();
        $this->opens()->recordOpen($userId, self::buildUnreadView()->toKey());

        self::assertStringContainsString('Warmed the list cache for 1 user.', $this->runWarm()->getDisplay());
    }

    private static function buildUnreadView(): ListViewModel
    {
        $view = ListViewModel::fromQuery(new EntryQuery(1, EntryView::Unread, limit: EntryQuery::MAX_LIMIT));
        self::assertNotNull($view);

        return $view;
    }

    private function users(): UserRepository
    {
        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);

        return $users;
    }

    private function stores(): ListCacheStores
    {
        $stores = self::getContainer()->get(ListCacheStores::class);
        self::assertInstanceOf(ListCacheStores::class, $stores);

        return $stores;
    }

    private function runWarm(): CommandTester
    {
        $clock = new MockClock('2026-12-09T10:00:00Z');
        $rebuilder = new ListPageRebuilder(
            new ListPageFiller($this->pages, $this->store(), $this->userChanges(), $clock),
            $this->opens(),
            $this->marks(),
            $this->store(),
            $this->userChanges(),
            $this->entityManager,
            $this->users(),
            $clock,
        );
        $tester = new CommandTester(new ListCacheWarmCommand(
            $this->stores(),
            $this->pool(),
            $rebuilder,
        ));
        $tester->execute([]);

        return $tester;
    }
}
