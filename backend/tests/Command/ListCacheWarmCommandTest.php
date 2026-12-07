<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ListCacheWarmCommand;
use App\Enum\EntryView;
use App\Enum\ListOrder;
use App\Repository\EntryQuery;
use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Redis\RedisProbe;
use App\Tests\Support\ListCache\FakeEntryListPages;
use App\Tests\Support\ListCache\ListCacheTestPrefix;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ListCacheWarmCommandTest extends TestCase
{
    private ListPageStore $store;

    private ListOpens $opens;

    private FakeEntryListPages $pages;

    public function testUnconfiguredSucceeds(): void
    {
        $tester = $this->runWarm('');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Redis is not configured.', $tester->getDisplay());
        self::assertSame([], $this->pages->queries);
    }

    public function testUnreachableSucceedsWithWarning(): void
    {
        $tester = $this->runWarm('redis://127.0.0.1:1');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('[WARNING] The list cache was not warmed', $tester->getDisplay());
        self::assertSame([], $this->pages->queries);
    }

    public function testWarmsEveryUserWithOpens(): void
    {
        $url = (string) getenv('REDIS_URL');
        if ('' === $url) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the list cache runs against Docker.');
        }
        $this->buildWarmCommand($url);
        $view = ListViewModel::fromQuery(new EntryQuery(1, EntryView::Unread, limit: EntryQuery::MAX_LIMIT));
        self::assertNotNull($view);
        $this->opens->recordOpen(1, $view->toKey());
        $this->opens->recordOpen(2, $view->toKey());

        $tester = $this->runWarm($url);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Warmed the list cache for 2 users.', $tester->getDisplay());
        self::assertNotNull($this->store->findPage(1, $view->formatPageKey(ListOrder::NewestFirst)));
        self::assertNotNull($this->store->findPage(2, $view->formatPageKey(ListOrder::OldestFirst)));
    }

    public function testOneWarmedUserIsNamedInTheSingular(): void
    {
        $url = (string) getenv('REDIS_URL');
        if ('' === $url) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the list cache runs against Docker.');
        }
        $this->buildWarmCommand($url);
        $view = ListViewModel::fromQuery(new EntryQuery(1, EntryView::Unread, limit: EntryQuery::MAX_LIMIT));
        self::assertNotNull($view);
        $this->opens->recordOpen(1, $view->toKey());

        self::assertStringContainsString('Warmed the list cache for 1 user.', $this->runWarm($url)->getDisplay());
    }

    private function runWarm(string $url): CommandTester
    {
        $tester = new CommandTester($this->buildWarmCommand($url));
        $tester->execute([]);

        return $tester;
    }

    private function buildWarmCommand(string $url): ListCacheWarmCommand
    {
        $factory = new RedisConnectionFactory($url);
        $connection = new ListCacheConnection($factory, new NullLogger(), ListCacheTestPrefix::build(), 'release');
        $this->store = new ListPageStore($connection);
        $this->opens = new ListOpens($connection, $this->store, new MockClock('2026-12-07T10:00:00Z'));
        $this->pages = new FakeEntryListPages();
        $rebuilder = new ListPageRebuilder(
            $this->store,
            $this->opens,
            new ListCacheMarks($connection),
            $this->pages,
            $this->createStub(EntityManagerInterface::class),
        );

        return new ListCacheWarmCommand(new RedisProbe($factory), $rebuilder);
    }
}
