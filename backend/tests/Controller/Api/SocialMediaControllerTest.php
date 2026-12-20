<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\User;
use App\Service\Outbound\Image\Exception\GuardedImageUnavailableException;
use App\Service\Outbound\Image\GuardedImageDownloader\GuardedImageDownloaderInterface;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\StubGuardedImageDownloader;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class SocialMediaControllerTest extends ApiTestCase
{
    private const string MEDIA = '/api/social/media';
    private const string MEDIA_URL = '/api/social/media/url';
    private const string IMAGE_URL = 'https://images.example.test/cat.png';

    protected function setUp(): void
    {
        self::bootKernel();
        $rateLimiterCache = self::getContainer()->get('test.cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterCache);
        $rateLimiterCache->clear();
        self::ensureKernelShutdown();
    }

    public function testRawImageBytesAreStaged(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('media-bytes@example.test');

        $client->request('POST', self::MEDIA, [], [], $this->imageHeaders($user), $this->png());

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $payload = $this->payload($client);
        self::assertNotSame('', $payload['id']);
        self::assertSame('image', $payload['mediaType']);
        self::assertSame('image/png', $payload['mimeType']);
        self::assertSame(8, $payload['width']);
        self::assertSame(6, $payload['height']);
        self::assertFalse($payload['animated']);
        self::assertStringStartsWith('data:image/jpeg;base64,', self::stringOf($payload['preview']));
    }

    public function testAUrlBodyIsStaged(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('media-url@example.test');
        $downloader = new StubGuardedImageDownloader();
        $downloader->willReturnBytes(self::IMAGE_URL, $this->png());
        self::getContainer()->set(GuardedImageDownloaderInterface::class, $downloader);

        $client->request('POST', self::MEDIA_URL, [], [], $this->jsonBearerFor($user), $this->urlBody());

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $payload = $this->payload($client);
        self::assertSame('image/png', $payload['mimeType']);
        self::assertSame(8, $payload['width']);
    }

    public function testANonImageUrlAnswersNotAnImage(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('media-not-image@example.test');
        $downloader = new StubGuardedImageDownloader();
        $downloader->willFail(self::IMAGE_URL, new GuardedImageUnavailableException('not an image'));
        self::getContainer()->set(GuardedImageDownloaderInterface::class, $downloader);

        $client->request('POST', self::MEDIA_URL, [], [], $this->jsonBearerFor($user), $this->urlBody());

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('social_media_not_an_image', $this->payload($client)['type']);
    }

    public function testAnInvalidUrlFailsValidation(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('media-bad-url@example.test');

        $client->request('POST', self::MEDIA_URL, [], [], $this->jsonBearerFor($user), '{"url":"not a url"}');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testAJsonBodyOnTheBytesPathAnswers415(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('media-json-bytes@example.test');

        $client->request('POST', self::MEDIA, [], [], $this->jsonBearerFor($user), $this->urlBody());

        self::assertResponseStatusCodeSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
    }

    public function testATooLargeBodyAnswers413(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('media-too-large@example.test');
        $body = $this->png() . str_repeat("\0", 20_000_001);

        $client->request('POST', self::MEDIA, [], [], $this->imageHeaders($user), $body);

        self::assertResponseStatusCodeSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        self::assertSame('social_media_too_large', $this->payload($client)['type']);
    }

    public function testAnUnsupportedTypeAnswers415(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('media-unsupported@example.test');

        $client->request('POST', self::MEDIA, [], [], $this->imageHeaders($user), 'definitely not an image');

        self::assertResponseStatusCodeSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        self::assertSame('social_media_unsupported', $this->payload($client)['type']);
    }

    public function testAnonymousIsRefused(): void
    {
        $client = self::createClient();

        $client->request('POST', self::MEDIA, [], [], ['CONTENT_TYPE' => 'image/png'], $this->png());

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testUploadsAreRateLimited(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->factory()->create('media-limit@example.test');
        $limiter = self::getContainer()->get('limiter.social_media_upload');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);
        $limiter->create('user-' . $user->requireId())->consume(60);

        $client->request('POST', self::MEDIA, [], [], $this->imageHeaders($user), $this->png());

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    /** @return array{HTTP_AUTHORIZATION: string, CONTENT_TYPE: string} */
    private function imageHeaders(User $user): array
    {
        return [...$this->bearerFor($user), 'CONTENT_TYPE' => 'image/png'];
    }

    private static function stringOf(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private function urlBody(): string
    {
        return json_encode(['url' => self::IMAGE_URL], \JSON_THROW_ON_ERROR);
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(8, 6);
        self::assertNotFalse($image);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
