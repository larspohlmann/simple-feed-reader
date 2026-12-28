<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\Entry;
use App\Enum\ListOrder;
use App\Http\EntryListPageJson;
use App\Repository\EntryQuery;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\SeedsFeedEntries;
use PHPUnit\Framework\Attributes\DataProvider;

final class EntryListPageJsonTest extends ApiTestCase
{
    use SeedsFeedEntries;

    public function testEqualsTheControllerPage(): void
    {
        $client = self::createClient();
        $user = $this->signIn($client, 'page-json@example.com');
        $this->seedFeedWithEntries($user, 3);

        $client->request('GET', '/api/entries?limit=100');
        self::assertResponseIsSuccessful();

        $pageJson = $this->pageJson()->buildPage(
            new EntryQuery($user->requireId(), limit: EntryQuery::MAX_LIMIT, order: ListOrder::NewestFirst),
        )->json;

        self::assertSame(
            json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
            json_decode($pageJson, true, flags: \JSON_THROW_ON_ERROR),
        );
        self::assertCount(3, $this->entriesOf($client));
    }

    public function testThePlainBuilderReportsTheCacheOff(): void
    {
        $client = self::createClient();
        $user = $this->signIn($client, 'page-json-source@example.com');

        $page = $this->pageJson()->buildPage(new EntryQuery($user->requireId(), limit: EntryQuery::MAX_LIMIT));

        self::assertSame(ListPageSource::DatabaseCacheOff, $page->source);
        self::assertNull($page->times);
    }

    /** @param list<string> $titles */
    #[DataProvider('provideFeedOrders')]
    public function testOnlyANetworkFeedListsItsPostsByPublishTime(string $feedUrl, array $titles): void
    {
        $client = self::createClient();
        $user = $this->signIn($client, 'page-json-order@example.com');
        $entityManager = $this->entityManager();
        $subscription = new NetworkFeedSubscriptions($entityManager)->subscribe($user, $feedUrl);
        foreach (['fetched last' => ['10:05', '10:39'], 'posted last' => ['10:30', '10:36']] as $title => $times) {
            $fetchedAt = new \DateTimeImmutable('2026-10-01T' . $times[1] . ':00Z');
            $entry = new Entry($subscription->getFeed(), $title, null, $title, $fetchedAt, $fetchedAt);
            $entry->setPublishedAt(new \DateTimeImmutable('2026-10-01T' . $times[0] . ':00Z'));
            $entityManager->persist($entry);
        }
        $entityManager->flush();

        $listed = [];
        $address = '/api/entries?limit=1&subscription=' . $subscription->requireId();
        $cursor = '';
        for ($page = 0; $page < 2; ++$page) {
            $client->request('GET', $address . $cursor);
            $nextCursor = $this->payload($client)['nextCursor'];
            self::assertIsString($nextCursor);
            $listed = [...$listed, ...array_column($this->entriesOf($client), 'title')];
            $cursor = '&cursor=' . $nextCursor;
        }

        self::assertSame($titles, $listed);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function provideFeedOrders(): iterable
    {
        yield 'a network feed' => [NetworkFeedSubscriptions::BLUESKY_PROFILE, ['posted last', 'fetched last']];
        yield 'an ordinary feed' => [NetworkFeedSubscriptions::PLAIN, ['fetched last', 'posted last']];
    }

    private function pageJson(): EntryListPageJson
    {
        $pageJson = self::getContainer()->get(EntryListPageJson::class);
        self::assertInstanceOf(EntryListPageJson::class, $pageJson);

        return $pageJson;
    }
}
