<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker\Handler;

use App\Entity\Entry;
use App\Entity\Headline;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\EntryView;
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
use App\Tests\Support\NetworkFeedSubscriptions;

final class RebuildListPagesHandlerTest extends ApiTestCase
{
    public function testNewEntryShowsAfterOneTick(): void
    {
        [$user, $subscription] = $this->warmUnreadList('new-entry-tick@example.com');

        $entryId = $this->ingestEntry($subscription);
        $this->handler()(new RebuildListPages());

        $page = $this->assertCachedUnreadPageMatchesDb($user);
        self::assertStringContainsString('"id":' . $entryId . ',', $page);
    }

    public function testDeletedEntryLeavesAfterOneTick(): void
    {
        [$user, $subscription] = $this->warmUnreadList('deleted-entry-tick@example.com');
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

    /**
     * @return array{User, Subscription}
     */
    private function warmUnreadList(string $email): array
    {
        if ('' === (string) getenv('REDIS_URL')) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the list cache runs against Docker.');
        }

        $client = self::createClient();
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
        $view = ListViewModel::fromQuery($query);
        self::assertNotNull($view);
        $store = self::getContainer()->get(ListPageStore::class);
        self::assertInstanceOf(ListPageStore::class, $store);
        $pageJson = self::getContainer()->get(EntryListPageJson::class);
        self::assertInstanceOf(EntryListPageJson::class, $pageJson);

        $page = $store->findPage($user->requireId(), $view->formatPageKey($query->order));

        self::assertSame($pageJson->buildPageJson($query), $page);

        return $page;
    }

    private function handler(): RebuildListPagesHandler
    {
        $handler = self::getContainer()->get(RebuildListPagesHandler::class);
        self::assertInstanceOf(RebuildListPagesHandler::class, $handler);

        return $handler;
    }
}
