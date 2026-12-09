<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ListCacheWarmCommand;
use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Enum\ListOrder;
use App\Repository\EntryQuery;
use App\Service\Library\ListCache\ListPageFiller;
use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Redis\RedisProbe;
use App\Tests\Support\ListCache\FakeEntryListPages;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\SwitchesListCache;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ListCacheWarmCommandTest extends KernelTestCase
{
    use ReadsListCacheServices;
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
        $this->opens()->recordOpen(1, $view->toKey());
        $this->opens()->recordOpen(2, $view->toKey());

        $tester = $this->runWarm('');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Warmed the list cache for 2 users.', $tester->getDisplay());
        self::assertNotNull($this->store()->findPage(1, $view->formatPageKey(ListOrder::NewestFirst)));
        self::assertNotNull($this->store()->findPage(2, $view->formatPageKey(ListOrder::OldestFirst)));
    }

    public function testOneWarmedUserIsNamedInTheSingular(): void
    {
        self::switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $this->opens()->recordOpen(1, self::buildUnreadView()->toKey());

        self::assertStringContainsString('Warmed the list cache for 1 user.', $this->runWarm('')->getDisplay());
    }

    private static function buildUnreadView(): ListViewModel
    {
        $view = ListViewModel::fromQuery(new EntryQuery(1, EntryView::Unread, limit: EntryQuery::MAX_LIMIT));
        self::assertNotNull($view);

        return $view;
    }

    private function runWarm(string $redisUrl): CommandTester
    {
        $clock = new MockClock('2026-12-09T10:00:00Z');
        $rebuilder = new ListPageRebuilder(
            new ListPageFiller($this->pages, $this->store(), $this->userChanges(), $clock),
            $this->opens(),
            $this->marks(),
            $this->store(),
            $this->createStub(EntityManagerInterface::class),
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
