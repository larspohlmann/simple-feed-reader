<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Service\Outbound\Fetch\DnsResolver\NativeDnsResolver;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\StaticDnsResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class DigestImageCheckControllerTest extends ApiTestCase
{
    private const string PATH = '/api/me/digest/image-check';

    protected function setUp(): void
    {
        // The limiter counts in a filesystem pool that outlives the run.
        self::bootKernel();
        $rateLimiterCache = self::getContainer()->get('test.cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterCache);
        $rateLimiterCache->clear();
        self::ensureKernelShutdown();
    }

    public function testAnAddressOnThisMachineIsNotPublic(): void
    {
        $client = self::createClient();
        $this->signIn($client, 'image-check@example.test');
        // macOS DNS has no record for localhost, Docker's has one.
        self::getContainer()->set(NativeDnsResolver::class, new StaticDnsResolver(['localhost' => ['127.0.0.1']]));

        $this->checkAddress($client, ['imageBaseUrl' => 'http://localhost:3333']);

        self::assertResponseIsSuccessful();
        self::assertSame(['result' => 'not_public'], $this->payload($client));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedBodies(): iterable
    {
        yield 'an address without a scheme' => [['imageBaseUrl' => 'images.example.com']];
        yield 'a missing key' => [['other' => null]];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('refusedBodies')]
    public function testABodyAgainstTheRulesIsRefused(array $body): void
    {
        $client = self::createClient();
        $this->signIn($client, 'image-check-refused@example.test');

        $this->checkAddress($client, $body);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testAnonymousIsRejected(): void
    {
        $client = self::createClient();

        $this->checkAddress($client, ['imageBaseUrl' => null]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testTheTwentyFirstCallInTheWindowIsThrottled(): void
    {
        $client = self::createClient();
        $this->signIn($client, 'image-check-throttled@example.test');
        $body = ['imageBaseUrl' => 'http://127.0.0.1:3333'];

        for ($attempt = 1; $attempt <= 20; ++$attempt) {
            $this->checkAddress($client, $body);
            self::assertResponseIsSuccessful(sprintf('attempt %d should still be accepted', $attempt));
        }
        $this->checkAddress($client, $body);

        $this->assertRejected($client, Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSame('rate_limited', $this->payload($client)['type']);
    }

    /** @param array<string, mixed> $body */
    private function checkAddress(KernelBrowser $client, array $body): void
    {
        $this->postJsonBody($client, self::PATH, $body);
    }
}
