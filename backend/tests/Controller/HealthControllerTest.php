<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Support\PointsRedisAtAClosedPort;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HealthControllerTest extends WebTestCase
{
    use PointsRedisAtAClosedPort;

    protected function tearDown(): void
    {
        $this->restoreRedisUrl();
        parent::tearDown();
    }

    public function testHealthReturnsOk(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/health');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');

        $payload = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($payload);
        self::assertSame('ok', $payload['status']);
    }

    public function testHealthStaysOkWithUnreachableRedis(): void
    {
        $this->pointRedisAtAClosedPort();
        $client = self::createClient();
        $client->request('GET', '/api/health');

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($payload);
        self::assertSame('ok', $payload['status']);
    }
}
