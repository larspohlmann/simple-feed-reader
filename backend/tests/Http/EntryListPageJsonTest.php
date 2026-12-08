<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Enum\ListOrder;
use App\Http\EntryListPageJson;
use App\Repository\EntryQuery;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\SeedsFeedEntries;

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
        self::assertNull($page->pageKey);
    }

    private function pageJson(): EntryListPageJson
    {
        $pageJson = self::getContainer()->get(EntryListPageJson::class);
        self::assertInstanceOf(EntryListPageJson::class, $pageJson);

        return $pageJson;
    }
}
