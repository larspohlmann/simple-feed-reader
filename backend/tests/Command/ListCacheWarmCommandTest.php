<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ListCacheWarmCommand;
use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Enum\ListOrder;
use App\Repository\EntryQuery;
use App\Repository\UserRepository;
use App\Service\Library\ListCache\ListPageFiller;
use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Redis\RedisProbe;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\FakeEntryListPages;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\SeedsUsers;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ListCacheWarmCommandTest extends DbTestCase
{
    use ReadsListCacheServices;
    use SeedsUsers;
    use SwitchesListCache;

    private const string UNREACHABLE_REDIS = 'redis://127.0.0.1:1';

    private FakeEntryListPages $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pages = new FakeEntryListPages();
    }

    public function testOffSucceedsAndSaysSo(): void
    {
        self::storeListCacheStore(ListCacheStore::Off);

        $tester = $this->runWarm('');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('List cache is turned off in the admin settings.', $tester->getDisplay());
        self::assertSame([], $this->pages->queries);
    }

    public function testUnreachableSucceedsWithWarning(): void
    {
        self::storeListCacheStore(ListCacheStore::Redis);

        $tester = $this->runWarm(self::UNREACHABLE_REDIS);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('[WARNING] The list cache was not warmed', $tester->getDisplay());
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

        $tester = $this->runWarm('');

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

        self::assertStringContainsString('Warmed the list cache for 1 user.', $this->runWarm('')->getDisplay());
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

    private function runWarm(string $redisUrl): CommandTester
    {
        $clock = new MockClock('2026-12-09T10:00:00Z');
        $rebuilder = new ListPageRebuilder(
            new ListPageFiller($this->pages, $this->store(), $this->userChanges(), $clock),
            $this->opens(),
            $this->marks(),
            $this->store(),
            $this->entityManager,
            $this->users(),
            $clock,
        );
        $tester = new CommandTester(new ListCacheWarmCommand(
            new RedisProbe(new RedisConnectionFactory($redisUrl)),
            $rebuilder,
            self::buildListCacheStores($redisUrl),
        ));
        $tester->execute([]);

        return $tester;
    }
}
