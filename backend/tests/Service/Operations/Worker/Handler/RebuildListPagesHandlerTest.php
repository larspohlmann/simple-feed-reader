<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker\Handler;

use App\Entity\Entry;
use App\Entity\Headline;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Http\EntryListPageJson;
use App\Repository\EntryQuery;
use App\Repository\RetentionRepository;
use App\Service\Ingestion\Ingest\EntryIngestor;
use App\Service\Ingestion\Ingest\Pass\FeedIngestContext;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Parser\Model\ParsedFeedModel;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Operations\Worker\Handler\RebuildListPagesHandler;
use App\Service\Operations\Worker\Message\RebuildListPages;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\NetworkFeedSubscriptions;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;

final class RebuildListPagesHandlerTest extends ApiTestCase
{
    use ReadsListCacheServices;
    use SwitchesListCache;

    public function testNewEntryShowsAfterOneTick(): void
    {
        [$user, $subscription] = $this->warmUnreadList($this->createFilesystemClient(), 'new-entry-tick@example.com');

        $entryId = $this->ingestEntry($subscription);
        $this->handler()(new RebuildListPages());

        $page = $this->assertCachedUnreadPageMatchesDb($user);
        self::assertStringContainsString('"id":' . $entryId . ',', $page);
    }

    public function testDeletedEntryLeavesAfterOneTick(): void
    {
        $client = $this->createFilesystemClient();
        [$user, $subscription] = $this->warmUnreadList($client, 'deleted-entry-tick@example.com');
        $entry = new NetworkFeedSubscriptions($this->entityManager())
            ->persistPost($subscription, 'doomed', '2026-10-08T00:00:00Z');
        $entryId = $entry->requireId();
        $this->handler()(new RebuildListPages());
        self::assertStringContainsString('"id":' . $entryId . ',', $this->assertCachedUnreadPageMatchesDb($user));

        $retention = self::getContainer()->get(RetentionRepository::class);
        self::assertInstanceOf(RetentionRepository::class, $retention);
        self::assertSame([$entryId], $retention->deleteUnprotectedEntries([$entryId]));
        $this->handler()(new RebuildListPages());

        self::assertStringNotContainsString('"id":' . $entryId . ',', $this->assertCachedUnreadPageMatchesDb($user));
    }

    public function testTheWorkerPrunesTheLog(): void
    {
        self::bootKernel();
        $clock = new MockClock('2026-12-09T10:00:00Z');
        self::getContainer()->set(ClockInterface::class, $clock);
        $userId = $this->factory()->create('worker-prunes@example.com')->requireId();
        $this->userChanges()->recordUnclassified($userId);
        $clock->modify('+1 day');
        $this->userChanges()->recordUnclassified($userId);

        $clock->modify('+15 days +1 second');
        $this->handler()(new RebuildListPages());

        self::assertCount(1, $this->userChanges()->findSince($userId, 0)->changes);
    }

    public function testADeletedReaderStillListedInTheCacheDoesNotStopTheRun(): void
    {
        $client = $this->createFilesystemClient();
        [$kept, $subscription] = $this->warmUnreadList($client, 'kept-reader-tick@example.com');
        $deleted = $this->factory()->create('deleted-reader-tick@example.com');
        $deletedId = $deleted->requireId();
        $this->opens()->recordOpen($deletedId, self::buildUnreadView($deletedId)->toKey());
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(User::class, $deletedId);
        self::assertInstanceOf(User::class, $reloaded);
        $this->entityManager()->remove($reloaded);
        $this->entityManager()->flush();
        $this->marks()->markUsersDirty([$deletedId, $kept->requireId()]);

        $entryId = $this->ingestEntry($this->reloadSubscription($subscription));
        $this->handler()(new RebuildListPages());

        self::assertStringContainsString('"id":' . $entryId . ',', $this->assertCachedUnreadPageMatchesDb($kept));
        self::assertNotContains($deletedId, $this->opens()->findUsersWithOpens());
    }

    private function createFilesystemClient(): KernelBrowser
    {
        $client = self::createClient();
        self::switchToEmptyListCacheStore(ListCacheStore::Filesystem);

        return $client;
    }

    /**
     * @return array{User, Subscription}
     */
    private function warmUnreadList(KernelBrowser $client, string $email): array
    {
        $user = $this->signIn($client, $email);
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($user, NetworkFeedSubscriptions::PLAIN);
        $fixtures->persistPost($subscription, 'kept', '2026-10-05T00:00:00Z');

        $client->request('GET', '/api/entries?view=unread&limit=100');
        self::assertResponseIsSuccessful();
        $this->handler()(new RebuildListPages());

        return [$user, $this->reloadSubscription($subscription)];
    }

    /** The rebuild clears the entity manager. */
    private function reloadSubscription(Subscription $subscription): Subscription
    {
        $reloaded = $this->entityManager()->find(Subscription::class, $subscription->requireId());
        self::assertInstanceOf(Subscription::class, $reloaded);

        return $reloaded;
    }

    private function ingestEntry(Subscription $subscription): int
    {
        $ingestor = self::getContainer()->get(EntryIngestor::class);
        self::assertInstanceOf(EntryIngestor::class, $ingestor);
        $item = new ParsedEntryModel(
            'fresh',
            'https://example.com/fresh',
            Headline::fromFeed('Fresh'),
            null,
            null,
            '<p>body</p>',
            new \DateTimeImmutable('2026-10-09T00:00:00Z'),
        );

        [$entry] = $ingestor->ingest(
            $subscription->getFeed(),
            new ParsedFeedModel('Feed', null, null, null, [$item]),
            new FeedIngestContext(new \DateTimeImmutable('2026-10-09T00:00:00Z'), null),
        );
        $this->entityManager()->flush();
        self::assertInstanceOf(Entry::class, $entry);

        return $entry->requireId();
    }

    private function assertCachedUnreadPageMatchesDb(User $user): string
    {
        $query = new EntryQuery($user->requireId(), EntryView::Unread, limit: EntryQuery::MAX_LIMIT);
        $view = self::buildUnreadView($user->requireId());
        $store = self::getContainer()->get(ListPageStore::class);
        self::assertInstanceOf(ListPageStore::class, $store);
        $pageJson = self::getContainer()->get(EntryListPageJson::class);
        self::assertInstanceOf(EntryListPageJson::class, $pageJson);

        $page = $store->findPage($user->requireId(), $view->formatPageKey($query->order))?->json;

        self::assertSame($pageJson->buildPage($query)->json, $page);

        return $page;
    }

    private static function buildUnreadView(int $userId): ListViewModel
    {
        $view = ListViewModel::fromQuery(new EntryQuery($userId, EntryView::Unread, limit: EntryQuery::MAX_LIMIT));
        self::assertNotNull($view);

        return $view;
    }

    private function handler(): RebuildListPagesHandler
    {
        $handler = self::getContainer()->get(RebuildListPagesHandler::class);
        self::assertInstanceOf(RebuildListPagesHandler::class, $handler);

        return $handler;
    }
}
