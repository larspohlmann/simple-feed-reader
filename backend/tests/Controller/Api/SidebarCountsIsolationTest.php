<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\YourStreamTuning;
use App\Enum\YourStreamPrecision;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\StoresYourStreamTuning;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class SidebarCountsIsolationTest extends ApiTestCase
{
    use StoresYourStreamTuning;

    #[DataProvider('provideFeatureCounts')]
    public function testAFailingFeatureCountLeavesTheSidebarStanding(string $table, string $countEndpoint): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$headers, $user] = $this->bearerAndUser('isolation@example.com');
        $this->storeYourStreamTuning($user, new YourStreamTuning(true, YourStreamPrecision::Balanced));
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->failQueriesMatching($table);

        $client->request('GET', $countEndpoint, server: $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);

        $client->request('GET', '/api/subscriptions', server: $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $client->request('GET', '/api/subscriptions/counts', server: $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideFeatureCounts(): iterable
    {
        yield 'For you' => ['recommendation_item', '/api/recommendations/count'];
        yield 'Your stream' => ['your_stream_entry', '/api/entries/your-stream/count'];
        yield 'notifications' => ['social_notification', '/api/me/notifications/count'];
    }
}
