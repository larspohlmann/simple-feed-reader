<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class HealthControllerTest extends WebTestCase
{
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

    public function testHealthStaysOkWhenRedisIsUnreachable(): void
    {
        $previous = $_SERVER['REDIS_URL'] ?? null;
        $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = 'redis://127.0.0.1:1';

        try {
            $client = self::createClient();
            $client->request('GET', '/api/health');

            self::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        } finally {
            unset($_ENV['REDIS_URL']);
            if (null === $previous) {
                unset($_SERVER['REDIS_URL']);
            } else {
                $_SERVER['REDIS_URL'] = $previous;
            }
        }
    }
}
