<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\User;
use App\Service\Social\Bluesky\BlueskyPostWriter;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Service\Social\Media\StagedMediaStore;
use App\Service\Social\Media\StagedVideoStore;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\PngImageFactory;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\RoutesSocialApis;
use App\Tests\Support\SocialApiWiring;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class SocialTextPostControllerTest extends ApiTestCase
{
    use RoutesSocialApis;

    private const array ROUTED_HOSTS = ['mastodon.example'];
    private const string INSTANCE = 'GET https://mastodon.example/api/v2/instance';
    private const string OWN_ACCOUNT = 'GET https://mastodon.example/api/v1/accounts/verify_credentials';
    private const string STATUSES = 'POST https://mastodon.example/api/v1/statuses';
    private const string MEDIA = 'POST https://mastodon.example/api/v2/media';
    private const string PDS_SESSION = 'POST https://pds.example.test/xrpc/com.atproto.server.createSession';
    private const string PDS_CREATE_RECORD = 'POST https://pds.example.test/xrpc/com.atproto.repo.createRecord';
    private const string COMPOSER = '/api/social/post-composer?network=';
    private const string POSTS = '/api/social/posts';
    private const string POST_ADDRESS = 'https://mastodon.example/users/alice/statuses/303';
    private const string POST_URL = 'https://mastodon.example/@alice/303';

    protected function setUp(): void
    {
        self::bootKernel();
        $rateLimiterCache = self::getContainer()->get('test.cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterCache);
        $rateLimiterCache->clear();
        self::ensureKernelShutdown();
    }

    public function testAnAnonymousCallerIsRefused(): void
    {
        $client = static::createClient();

        $client->request('GET', self::COMPOSER . 'mastodon');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        $client->request('POST', self::POSTS);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testThePostComposerStartsEmptyWithNothingAnsweredOrShared(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, [
            self::INSTANCE => new MockResponse('{"configuration":{"statuses":{"max_characters":1000}}}'),
            self::OWN_ACCOUNT => new MockResponse('{"id":"1","source":{"privacy":"unlisted"}}'),
        ]);
        $user = $this->signIn($client, 'post-composer-mastodon@example.test');
        $account = $this->mastodonAccountOf($user);

        $client->request('GET', self::COMPOSER . 'mastodon');

        self::assertResponseIsSuccessful();
        self::assertSame([
            'accounts' => [['id' => $account->requireId(), 'handle' => '@alice@mastodon.example']],
            'accountId' => $account->requireId(),
            'canSend' => true,
            'maxCharacters' => 1000,
            'visibility' => 'unlisted',
            'lemmy' => null,
            'media' => [
                'maxAttachments' => 4,
                'mimeTypes' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
                'maxBytes' => 16_777_216,
                'maxAnimatedBytes' => 16_777_216,
                'maxPixels' => 33_177_600,
                'maxAltText' => 1500,
                'takesAnimatedGif' => true,
                'video' => [
                    'mimeTypes' => ['video/mp4', 'video/quicktime', 'video/webm'],
                    'maxBytes' => 60_000_000,
                    'maxDurationMs' => null,
                    'maxPixels' => 8_294_400,
                ],
            ],
            'kind' => 'post',
            'text' => '',
            'subject' => null,
        ], $this->payload($client));
    }

    public function testThePostComposerOnBlueskyStartsFromItsGraphemeLimit(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, []);
        $user = $this->signIn($client, 'post-composer-bluesky@example.test');
        $this->blueskyAccountOf($user);

        $client->request('GET', self::COMPOSER . 'bluesky');

        self::assertResponseIsSuccessful();
        $context = $this->payload($client);
        self::assertSame(BlueskyPostWriter::MAX_GRAPHEMES, $context['maxCharacters']);
        self::assertIsArray($context['media']);
        self::assertSame([
            'mimeTypes' => ['video/mp4', 'video/quicktime', 'video/webm'],
            'maxBytes' => 60_000_000,
            'maxDurationMs' => 600_000,
            'maxPixels' => null,
        ], $context['media']['video']);
        self::assertSame([], $this->http->requests);
    }

    public function testThePostComposerNeedsAKnownNetwork(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, []);
        $this->signIn($client, 'post-composer-network@example.test');

        $client->request('GET', self::COMPOSER . 'friendica');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $client->request('GET', '/api/social/post-composer');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testATextPostIsPublishedOnMastodonWithTheComposersChoicesAndNothingAttached(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, [
            self::INSTANCE => new MockResponse('{}'),
            self::STATUSES => self::published(),
        ]);
        $user = $this->signIn($client, 'text-post-mastodon@example.test');
        $this->mastodonAccountOf($user);

        $this->send($client, ['network' => 'mastodon', 'text' => 'Just a thought', 'visibility' => 'unlisted']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['address' => self::POST_ADDRESS, 'url' => self::POST_URL], $this->payload($client));
        self::assertSame([self::INSTANCE, self::STATUSES], $this->routesAsked());
        self::assertSame(
            ['status' => 'Just a thought', 'visibility' => 'unlisted'],
            json_decode($this->http->requests[1]['body'], true),
        );
    }

    public function testATextPostIsPublishedOnBlueskyWithoutAnEmbedOrAReply(): void
    {
        $client = $this->clientRouting([...self::ROUTED_HOSTS, 'pds.example.test'], [
            self::PDS_SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::PDS_CREATE_RECORD => new MockResponse(
                '{"uri":"at://did:plc:alice/app.bsky.feed.post/3new","cid":"bafy-new"}',
            ),
        ]);
        $user = $this->signIn($client, 'text-post-bluesky@example.test');
        $this->blueskyAccountOf($user);

        $this->send($client, ['network' => 'bluesky', 'text' => 'Just a thought']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $createRecord = array_last($this->http->requests);
        self::assertIsArray($createRecord);
        $created = json_decode($createRecord['body'], true);
        self::assertIsArray($created);
        self::assertIsArray($created['record']);
        self::assertSame('Just a thought', $created['record']['text']);
        self::assertArrayNotHasKey('embed', $created['record']);
        self::assertArrayNotHasKey('reply', $created['record']);
    }

    public function testABlankTextPostIsRejectedBeforeAnyCall(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, []);
        $user = $this->signIn($client, 'text-post-blank@example.test');
        $this->mastodonAccountOf($user);

        $this->send($client, ['network' => 'mastodon', 'text' => "  \n "]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([], $this->http->requests);
    }

    public function testAnImageOnlyPostIsAccepted(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, [
            self::INSTANCE => new MockResponse('{}'),
            self::MEDIA => new MockResponse('{"id":"m1"}'),
            self::STATUSES => self::published(),
        ]);
        $user = $this->signIn($client, 'text-post-image-only@example.test');
        $this->mastodonAccountOf($user);
        $stagedId = $this->stageImageFor($client, $user);

        $this->send($client, [
            'network' => 'mastodon',
            'text' => '',
            'media' => [['id' => $stagedId, 'altText' => 'A cat']],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    public function testAStagedVideoReachesTheBlueskyPostsEmbed(): void
    {
        $blob = ['$type' => 'blob', 'ref' => ['$link' => 'bafkrei-film'], 'mimeType' => 'video/mp4'];
        $json = static fn (array $body): MockResponse => new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR));
        $client = $this->clientAnsweredBy(
            ['pds.example.test', 'video.bsky.app'],
            RoutedHttpClient::answering(static fn (string $method, string $url): MockResponse => match (true) {
                str_ends_with($url, 'createSession') => SocialApiWiring::blueskySessionAnswer('jwt-1'),
                str_contains($url, 'getServiceAuth') => $json(['token' => 'service-token']),
                str_ends_with($url, 'startUpload') => $json(['jobId' => 'job-1']),
                str_contains($url, 'uploadPart') => $json([]),
                str_ends_with($url, 'finishUpload') => $json([]),
                str_contains($url, 'getJobStatus') => $json(['jobStatus' => ['blob' => $blob]]),
                str_ends_with($url, 'createRecord') => $json(
                    ['uri' => 'at://did:plc:alice/app.bsky.feed.post/3new', 'cid' => 'bafy-new'],
                ),
                default => self::fail('Unrouted request: ' . $method . ' ' . $url),
            }),
        );
        $user = $this->signIn($client, 'text-post-video@example.test');
        $this->blueskyAccountOf($user);
        $video = $this->stageVideoFor($client, $user);

        try {
            $this->send($client, [
                'network' => 'bluesky',
                'text' => '',
                'media' => [['id' => $video->id, 'altText' => 'A film']],
            ]);
        } finally {
            new Filesystem()->remove(\dirname($video->path));
        }

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $created = json_decode(array_last($this->http->requests)['body'] ?? '', true);
        self::assertIsArray($created);
        self::assertIsArray($created['record']);
        self::assertSame([
            '$type' => 'app.bsky.embed.video',
            'video' => $blob,
            'alt' => 'A film',
            'aspectRatio' => ['width' => 640, 'height' => 360],
            'presentation' => 'default',
        ], $created['record']['embed']);
    }

    public function testAStagedVideoReachesTheMastodonStatusAsItsMedia(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, [
            self::INSTANCE => new MockResponse('{}'),
            self::MEDIA => new MockResponse('{"id":"v1"}'),
            self::STATUSES => self::published(),
        ]);
        $user = $this->signIn($client, 'text-post-mastodon-video@example.test');
        $this->mastodonAccountOf($user);
        $video = $this->stageVideoFor($client, $user);

        try {
            $this->send($client, [
                'network' => 'mastodon',
                'text' => '',
                'media' => [['id' => $video->id, 'altText' => 'A film']],
            ]);
        } finally {
            new Filesystem()->remove(\dirname($video->path));
        }

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $status = json_decode(array_last($this->http->requests)['body'] ?? '', true);
        self::assertIsArray($status);
        self::assertSame(['v1'], $status['media_ids']);
    }

    public function testABlankPostWithoutMediaIsStillRefused(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, []);
        $user = $this->signIn($client, 'text-post-blank-media@example.test');
        $this->mastodonAccountOf($user);

        $this->send($client, ['network' => 'mastodon', 'text' => ' ', 'media' => []]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([], $this->http->requests);
    }

    public function testAnUnknownStagedImageIsNotFound(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, []);
        $user = $this->signIn($client, 'text-post-unknown-media@example.test');
        $this->mastodonAccountOf($user);

        $this->send($client, [
            'network' => 'mastodon',
            'text' => 'Hi',
            'media' => [['id' => '9b2f6c1e-4a7d-4c1b-8f3e-2d5a6b7c8d9e']],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame('staged_media_not_found', $this->payload($client)['type']);
    }

    public function testMoreThanTenImagesAreRefused(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, []);
        $user = $this->signIn($client, 'text-post-many-media@example.test');
        $this->mastodonAccountOf($user);
        $media = array_map(
            static fn (int $index): array => ['id' => sprintf('9b2f6c1e-4a7d-4c1b-8f3e-2d5a6b7c80%02d', $index)],
            range(1, 11),
        );

        $this->send($client, ['network' => 'mastodon', 'text' => 'Hi', 'media' => $media]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertArrayHasKey('media', $this->errorsOf($client));
        self::assertSame([], $this->http->requests);
    }

    public function testTheSameImageTwiceIsRefused(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, []);
        $user = $this->signIn($client, 'text-post-duplicate-media@example.test');
        $this->mastodonAccountOf($user);
        $stagedId = $this->stageImageFor($client, $user);

        $this->send($client, [
            'network' => 'mastodon',
            'text' => 'Hi',
            'media' => [['id' => $stagedId], ['id' => $stagedId]],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertArrayHasKey('media', $this->errorsOf($client));
        self::assertSame([], $this->http->requests);
    }

    /** @return array<array-key, mixed> */
    private function errorsOf(KernelBrowser $client): array
    {
        $errors = $this->payload($client)['errors'] ?? null;
        self::assertIsArray($errors);

        return $errors;
    }

    public function testATextPostOnLemmyIsRefusedBeforeAnyCall(): void
    {
        $client = $this->clientRouting(['lemmy.example'], []);
        $user = $this->signIn($client, 'text-post-lemmy@example.test');
        $this->lemmyAccountOf($user);

        $client->request('GET', self::COMPOSER . 'lemmy');
        self::assertSame('social_post_refused', $this->payload($client)['type']);

        $this->send($client, ['network' => 'lemmy', 'text' => 'Hi']);
        self::assertSame('social_post_refused', $this->payload($client)['type']);
        self::assertSame([], $this->http->requests);
    }

    public function testATextPostWithoutAnAccountOnTheNetworkIsRefused(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, []);
        $this->signIn($client, 'text-post-no-account@example.test');

        $this->send($client, ['network' => 'mastodon', 'text' => 'Hi']);

        self::assertSame('social_account_missing', $this->payload($client)['type']);
        self::assertSame([], $this->http->requests);
    }

    private function stageImageFor(KernelBrowser $client, User $user): string
    {
        $stagedId = '9b2f6c1e-4a7d-4c1b-8f3e-2d5a6b7c8d9e';
        $store = $client->getContainer()->get(StagedMediaStore::class);
        self::assertInstanceOf(StagedMediaStore::class, $store);
        $ownerId = $user->requireId();
        $store->saveMedia(
            new StagedMediaModel(
                $stagedId,
                $ownerId,
                MediaType::Image,
                'image/png',
                PngImageFactory::bytes(10, 10),
                10,
                10,
                false,
                'data:',
            ),
        );

        return $stagedId;
    }

    private function stageVideoFor(KernelBrowser $client, User $user): StagedVideoModel
    {
        $store = $client->getContainer()->get(StagedVideoStore::class);
        self::assertInstanceOf(StagedVideoStore::class, $store);
        $id = Uuid::v7()->toRfc4122();
        $path = $store->prepareVideoPath($user->requireId(), $id);
        file_put_contents($path, 'film');
        $facts = new VideoFactsModel(640, 360, 1500);
        $video = new StagedVideoModel($id, $user->requireId(), 'video/mp4', $path, 4, $facts);
        $store->saveVideo($video);

        return $video;
    }

    /** @param array<string, mixed> $body */
    private function send(KernelBrowser $client, array $body): void
    {
        $client->request(
            'POST',
            self::POSTS,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($body, \JSON_THROW_ON_ERROR),
        );
    }

    private static function published(): MockResponse
    {
        return new MockResponse(json_encode(
            ['id' => '303', 'uri' => self::POST_ADDRESS, 'url' => self::POST_URL],
            \JSON_THROW_ON_ERROR,
        ));
    }
}
