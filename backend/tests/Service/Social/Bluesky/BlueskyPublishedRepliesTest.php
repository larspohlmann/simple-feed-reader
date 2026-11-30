<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky;

use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;
use App\Service\Outbound\Fetch\HostThrottle;
use App\Service\Social\Bluesky\BlueskyPublishedReplies;
use App\Service\Social\Bluesky\Model\BlueskySentPostModel;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\SocialApiWiring;
use App\Tests\Support\StubFeedFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class BlueskyPublishedRepliesTest extends TestCase
{
    private const string REPLY_URI = 'at://did:plc:alice/app.bsky.feed.post/3rep';
    private const string HANDLE_FORM_URI = 'at://alice.test/app.bsky.feed.post/3rep';
    private const string GET_POSTS = 'GET https://pds.example.test/xrpc/app.bsky.feed.getPosts';
    private const string GET_PROFILES
        = 'https://public.api.bsky.app/xrpc/app.bsky.actor.getProfiles?actors=did%3Aplc%3Aalice';

    private StubFeedFetcher $appView;
    private HostThrottle $throttle;

    protected function setUp(): void
    {
        $clock = new MockClock('2026-11-30 10:00:00');
        $this->appView = new StubFeedFetcher();
        $this->throttle = new HostThrottle(new ArrayAdapter(clock: $clock), $clock);
    }

    public function testAnIndexedReplyIsTheAppViewsView(): void
    {
        $http = self::answeringPosts(self::posts([self::view('Alice (AppView)')]));

        $comment = $this->published($http)->findComment(self::sent(), null);

        self::assertSame('Alice (AppView)', $comment?->author->name);
        self::assertSame([], $this->appView->fetchedUrls);
        self::assertSame(
            [self::GET_POSTS . '?uris=' . rawurlencode(self::REPLY_URI)],
            self::postReads($http),
        );
    }

    public function testAReplyTheAppViewHasNotIndexedRendersFromItsRecordAndTheProfile(): void
    {
        $this->appView->willReturnBody(self::GET_PROFILES, self::profiles());

        $comment = $this->published(self::answeringPosts(self::posts([])))
            ->findComment(self::sent(), 'at://did:plc:alice/app.bsky.feed.post/3own');

        self::assertNotNull($comment);
        self::assertSame('Alice', $comment->author->name);
        self::assertSame('@alice.test', $comment->author->handle);
        self::assertSame('https://cdn.example/a.jpg', $comment->author->avatarUrl);
        self::assertStringContainsString('<a href="https://x.test"', $comment->html);
        self::assertTrue($comment->byEntryAuthor);
        self::assertSame(self::REPLY_URI, $comment->post?->address);
        self::assertSame([self::GET_PROFILES], $this->appView->fetchedUrls);
    }

    #[DataProvider('failedPostReads')]
    public function testAFailedPostReadFallsBackToTheRecord(MockResponse $answer): void
    {
        $this->appView->willReturnBody(self::GET_PROFILES, self::profiles());

        $comment = $this->published(self::answeringPosts($answer))->findComment(self::sent(), null);

        self::assertSame('Alice', $comment?->author->name);
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function failedPostReads(): iterable
    {
        yield 'unreachable' => [new MockResponse('', ['http_code' => Response::HTTP_BAD_GATEWAY])];
        yield 'throttled' => [new MockResponse('', ['http_code' => Response::HTTP_TOO_MANY_REQUESTS])];
        yield 'rejected credentials' => [new MockResponse('{}', ['http_code' => Response::HTTP_UNAUTHORIZED])];
    }

    public function testWithoutThePostOrAnUnreachableProfileThereIsNoComment(): void
    {
        $this->appView->willThrow(
            self::GET_PROFILES,
            new FeedUnreachableException('HTTP 502', Response::HTTP_BAD_GATEWAY),
        );

        self::assertNull($this->published(self::answeringPosts(self::posts([])))->findComment(self::sent(), null));
    }

    public function testWithoutThePostOrAKnownProfileThereIsNoComment(): void
    {
        $this->appView->willReturnBody(self::GET_PROFILES, '{"profiles":[]}');

        self::assertNull($this->published(self::answeringPosts(self::posts([])))->findComment(self::sent(), null));
    }

    public function testAnAnswerWithoutProfilesIsNoComment(): void
    {
        $this->appView->willReturnBody(self::GET_PROFILES, '{"error":"x"}');

        self::assertNull($this->published(self::answeringPosts(self::posts([])))->findComment(self::sent(), null));
    }

    public function testAThrottledAppViewIsNotAskedForTheProfile(): void
    {
        $this->throttle->record(self::GET_PROFILES, 60);

        self::assertNull($this->published(self::answeringPosts(self::posts([])))->findComment(self::sent(), null));
        self::assertSame([], $this->appView->fetchedUrls);
    }

    private function published(RoutedHttpClient $http): BlueskyPublishedReplies
    {
        return SocialApiWiring::blueskyPublishedReplies($http->client(), $this->appView, $this->throttle);
    }

    private static function sent(): BlueskySentPostModel
    {
        return new BlueskySentPostModel(SocialApiWiring::blueskyAccount(), self::HANDLE_FORM_URI, [
            'text' => 'Hi https://x.test',
            'facets' => [[
                'index' => ['byteStart' => 3, 'byteEnd' => 17],
                'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://x.test']],
            ]],
            'createdAt' => '2026-11-30T10:00:00.000Z',
        ]);
    }

    private static function answeringPosts(MockResponse $posts): RoutedHttpClient
    {
        return RoutedHttpClient::answering(static fn (string $method, string $url): MockResponse => match (true) {
            str_contains($url, 'createSession') => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            default => $posts,
        });
    }

    /** @return list<string> */
    private static function postReads(RoutedHttpClient $http): array
    {
        return array_values(array_filter(
            $http->requestLines(),
            static fn (string $line): bool => str_starts_with($line, self::GET_POSTS),
        ));
    }

    /** @param list<array<string, mixed>> $posts */
    private static function posts(array $posts): MockResponse
    {
        return new MockResponse(json_encode(['posts' => $posts], \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private static function view(string $displayName): array
    {
        return [
            'uri' => self::REPLY_URI,
            'cid' => 'bafy-rep',
            'author' => ['did' => 'did:plc:alice', 'handle' => 'alice.test', 'displayName' => $displayName],
            'record' => ['$type' => 'app.bsky.feed.post', 'text' => 'Hi', 'createdAt' => '2026-11-30T10:00:00.000Z'],
            'likeCount' => 0,
            'repostCount' => 0,
            'replyCount' => 0,
            'quoteCount' => 0,
            'indexedAt' => '2026-11-30T10:00:01.000Z',
        ];
    }

    private static function profiles(): string
    {
        return json_encode(['profiles' => [[
            'did' => 'did:plc:alice',
            'handle' => 'alice.test',
            'displayName' => 'Alice',
            'avatar' => 'https://cdn.example/a.jpg',
        ]]], \JSON_THROW_ON_ERROR);
    }
}
