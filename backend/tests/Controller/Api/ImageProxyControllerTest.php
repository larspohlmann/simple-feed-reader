<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Service\Outbound\Image\Exception\ImageRefusedException;
use App\Service\Outbound\Image\Exception\InvalidImageUrlException;
use App\Service\Outbound\Image\ImageProxy\ImageProxyInterface;
use App\Service\Outbound\Image\Model\ProxiedImageModel;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\StubImageProxy;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class ImageProxyControllerTest extends ApiTestCase
{
    private const string IMAGE = 'https://www.oxmoxhh.de/wp-content/uploads/2026/09/cover-413x450.png';

    protected function setUp(): void
    {
        self::bootKernel();
        $rateLimiterCache = self::getContainer()->get('test.cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterCache);
        $rateLimiterCache->clear();
        self::ensureKernelShutdown();
    }

    private function install(ProxiedImageModel|\Throwable $answer): StubImageProxy
    {
        $proxy = new StubImageProxy($answer);
        self::getContainer()->set(ImageProxyInterface::class, $proxy);

        return $proxy;
    }

    public function testServesTheProxiedImage(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('image-proxy-ok@example.com'));
        $proxy = $this->install(new ProxiedImageModel('png-bytes', 'image/png'));

        $client->request('GET', '/api/image-proxy', ['url' => self::IMAGE], [], $headers);

        self::assertResponseIsSuccessful();
        self::assertSame('png-bytes', $client->getResponse()->getContent());
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertSame([self::IMAGE], $proxy->fetched);
    }

    public function testAnUnavailableImageIsA404Problem(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('image-proxy-refused@example.com'));
        $this->install(new ImageRefusedException(self::IMAGE . ': HTTP 403'));

        $client->request('GET', '/api/image-proxy', ['url' => self::IMAGE], [], $headers);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    public function testABadUrlIsA400Problem(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('image-proxy-bad@example.com'));
        $this->install(new InvalidImageUrlException('Not an http(s) URL: file:///etc/passwd'));

        $client->request('GET', '/api/image-proxy', ['url' => 'file:///etc/passwd'], [], $headers);

        self::assertResponseStatusCodeSame(400);
    }

    public function testRequiresABearer(): void
    {
        $client = self::createClient();
        $proxy = $this->install(new ProxiedImageModel('png-bytes', 'image/png'));

        $client->request('GET', '/api/image-proxy', ['url' => self::IMAGE]);

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $proxy->fetched);
    }

    public function testRateLimitsPerUser(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $headers = $this->bearerFor($this->factory()->create('image-proxy-limit@example.com'));
        $proxy = $this->install(new ProxiedImageModel('png-bytes', 'image/png'));

        for ($attempt = 0; $attempt < 300; $attempt++) {
            $client->request('GET', '/api/image-proxy', ['url' => self::IMAGE], [], $headers);
        }
        self::assertResponseIsSuccessful();

        $client->request('GET', '/api/image-proxy', ['url' => self::IMAGE], [], $headers);
        self::assertResponseStatusCodeSame(429);
        self::assertCount(300, $proxy->fetched);
    }

    public function testTheOfflineSyncSpendsItsOwnBudget(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->factory()->create('image-proxy-offline-own@example.com');
        $headers = $this->bearerFor($user);
        $this->install(new ProxiedImageModel('png-bytes', 'image/png'));
        $imageProxyLimiter = self::getContainer()->get('limiter.image_proxy');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $imageProxyLimiter);
        $imageProxyLimiter->create('user-' . $user->requireId())->consume(300);

        $client->request('GET', '/api/image-proxy', ['url' => self::IMAGE], [], $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);

        $client->request('GET', '/api/image-proxy', ['url' => self::IMAGE, 'for' => 'offline'], [], $headers);
        self::assertResponseIsSuccessful();
    }

    public function testRateLimitsTheOfflineSyncPerUser(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->factory()->create('image-proxy-offline-limit@example.com');
        $headers = $this->bearerFor($user);
        $this->install(new ProxiedImageModel('png-bytes', 'image/png'));
        $offlineLimiter = self::getContainer()->get('limiter.offline_image_proxy');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $offlineLimiter);
        $offlineLimiter->create('user-' . $user->requireId())->consume(1500);

        $client->request('GET', '/api/image-proxy', ['url' => self::IMAGE, 'for' => 'offline'], [], $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);

        $client->request('GET', '/api/image-proxy', ['url' => self::IMAGE], [], $headers);
        self::assertResponseIsSuccessful();
    }

    public function testAnUnknownPurposeIsABadRequest(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('image-proxy-purpose@example.com'));
        $this->install(new ProxiedImageModel('png-bytes', 'image/png'));

        $client->request('GET', '/api/image-proxy', ['url' => self::IMAGE, 'for' => 'prefetch'], [], $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }
}
