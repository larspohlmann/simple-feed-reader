<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\User;
use App\Tests\Support\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class SocialVideoUploadControllerTest extends ApiTestCase
{
    private const string UPLOADS = '/api/social/media/uploads';
    private const string VIDEO = "\0\0\0\x20ftypisom\0\0\x02\0and the rest of the film";

    protected function setUp(): void
    {
        self::bootKernel();
        $rateLimiterCache = self::getContainer()->get('test.cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterCache);
        $rateLimiterCache->clear();
        $this->removeStagedVideos();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        self::bootKernel();
        $this->removeStagedVideos();
        parent::tearDown();
    }

    public function testAVideoIsUploadedInChunks(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('video-chunks@example.test');

        $this->start($client, $user, $this->startBody(['width' => 640, 'height' => 360, 'durationMs' => 1500]));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $started = $this->payload($client);
        $id = self::idFrom($started);
        self::assertSame(['id' => $id, 'chunkBytes' => 8_000_000, 'chunkCount' => 1], $started);

        $this->sendChunk($client, $user, $id);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->finish($client, $user, $id);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([
            'id' => $id,
            'mediaType' => 'video',
            'mimeType' => 'video/mp4',
            'width' => 640,
            'height' => 360,
            'durationMs' => 1500,
            'sizeBytes' => \strlen(self::VIDEO),
            'animated' => false,
            'preview' => null,
        ], $this->payload($client));
    }

    public function testUnknownDimensionsAnswerNull(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('video-unknown@example.test');
        $this->start($client, $user, $this->startBody());
        $id = self::idFrom($this->payload($client));
        $this->sendChunk($client, $user, $id);

        $this->finish($client, $user, $id);

        $video = $this->payload($client);
        self::assertSame([null, null, null], [$video['width'], $video['height'], $video['durationMs']]);
    }

    public function testATooLargeVideoAnswersItsProblem(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('video-large@example.test');

        $this->start($client, $user, $this->startBody(['sizeBytes' => 60_000_001]));

        $this->assertRejected($client, Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        self::assertSame('social_video_too_large', $this->payload($client)['type']);
    }

    public function testAnUndeclarableTypeIsRefusedAtTheStart(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('video-matroska@example.test');

        $this->start($client, $user, $this->startBody(['mimeType' => 'video/x-matroska']));

        $this->assertRejected($client, Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        self::assertSame('social_media_unsupported', $this->payload($client)['type']);
    }

    public function testAMissingChunkAnswersIncomplete(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('video-missing@example.test');
        $this->start($client, $user, $this->startBody());

        $this->finish($client, $user, self::idFrom($this->payload($client)));

        $this->assertRejected($client, Response::HTTP_CONFLICT);
        self::assertSame('social_video_upload_incomplete', $this->payload($client)['type']);
    }

    public function testOnlyTheStartCountsAgainstTheUploadLimit(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->factory()->create('video-limit@example.test');
        $limiter = self::getContainer()->get('limiter.social_media_upload');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);
        $limiter->create('user-' . $user->requireId())->consume(59);

        $this->start($client, $user, $this->startBody());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = self::idFrom($this->payload($client));
        $this->start($client, $user, $this->startBody());
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);

        $this->sendChunk($client, $user, $id);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    public function testRemovingAnUploadDropsIt(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('video-remove@example.test');
        $this->start($client, $user, $this->startBody());
        $id = self::idFrom($this->payload($client));

        $client->request('DELETE', self::UPLOADS . '/' . $id, [], [], $this->bearerFor($user));
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->finish($client, $user, $id);

        $this->assertRejected($client, Response::HTTP_NOT_FOUND);
        self::assertSame('staged_media_not_found', $this->payload($client)['type']);
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('invalidStarts')]
    public function testAnInvalidStartFailsValidation(array $fields): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('video-invalid@example.test');

        $this->start($client, $user, $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidStarts(): iterable
    {
        yield 'no bytes' => [['sizeBytes' => 0, 'mimeType' => 'video/mp4']];
        yield 'no width' => [['sizeBytes' => 1, 'mimeType' => 'video/mp4', 'width' => 0]];
        yield 'no height' => [['sizeBytes' => 1, 'mimeType' => 'video/mp4', 'height' => 0]];
        yield 'a negative duration' => [['sizeBytes' => 1, 'mimeType' => 'video/mp4', 'durationMs' => -1]];
        yield 'a missing size' => [['mimeType' => 'video/mp4']];
        yield 'a blank type' => [['sizeBytes' => 1, 'mimeType' => '']];
    }

    public function testAnonymousIsRefused(): void
    {
        $client = self::createClient();

        $this->postJsonBody($client, self::UPLOADS, $this->startBody());

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function startBody(array $fields = []): array
    {
        return ['sizeBytes' => \strlen(self::VIDEO), 'mimeType' => 'video/mp4', ...$fields];
    }

    /** @param array<string, mixed> $body */
    private function start(KernelBrowser $client, User $user, array $body): void
    {
        $this->postJsonBody($client, self::UPLOADS, $body, $this->bearerFor($user));
    }

    private function sendChunk(KernelBrowser $client, User $user, string $id): void
    {
        $headers = [...$this->bearerFor($user), 'CONTENT_TYPE' => 'application/octet-stream'];
        $client->request('PUT', self::UPLOADS . '/' . $id . '/chunks/1', [], [], $headers, self::VIDEO);
    }

    private function finish(KernelBrowser $client, User $user, string $id): void
    {
        $client->request('POST', self::UPLOADS . '/' . $id . '/finish', [], [], $this->bearerFor($user));
    }

    /** @param array<string, mixed> $payload */
    private static function idFrom(array $payload): string
    {
        self::assertIsString($payload['id']);

        return $payload['id'];
    }

    private function removeStagedVideos(): void
    {
        new Filesystem()->remove(self::getContainer()->getParameter('social_video_directory'));
    }
}
