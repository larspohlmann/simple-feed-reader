<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Discussion;
use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\CommentsLoad;
use App\Enum\FeedPlatform;
use App\Service\Content\Comments\CommentsCache;
use App\Service\Content\Comments\CommentsLoader;
use App\Service\Content\Comments\CommentsSource\CommentsSourceInterface;
use App\Service\Content\Comments\Model\CommentAuthorModel;
use App\Service\Content\Comments\Model\CommentsAnswerModel;
use App\Service\Content\Comments\Model\CommentsAudienceModel;
use App\Service\Content\Comments\Model\CommentsPageModel;
use App\Service\Content\Comments\Model\EntryCommentModel;
use App\Service\Content\Comments\Pass\CommentsRequest;
use App\Service\Outbound\Fetch\Exception\FeedThrottledException;
use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;
use App\Service\Outbound\Fetch\FeedFetcher\FeedFetcherInterface;
use App\Service\Outbound\Fetch\Model\FetchResponseModel;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\RoutesSocialApis;
use App\Tests\Support\SignsReaderUrls;
use App\Tests\Support\StubFeedFetcher;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class EntryCommentsControllerTest extends ApiTestCase
{
    use RoutesSocialApis;
    use SignsReaderUrls;

    private const string THREAD = 'https://www.reddit.com/r/PHP/comments/1woq4he/what_is_your_php_stack_2026/';
    private const string FEED = self::THREAD . '.rss';
    private const array ROUTED_HOSTS = ['mastodon.social'];
    private const string PUBLIC_CONTEXT = 'GET https://mastodon.social/api/v1/statuses/110/context';

    protected function setUp(): void
    {
        self::bootKernel();
        $rateLimiterCache = self::getContainer()->get('test.cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterCache);
        $rateLimiterCache->clear();
        foreach (['host_throttle.cache', 'comments.cache'] as $poolId) {
            $pool = self::getContainer()->get($poolId);
            self::assertInstanceOf(CacheItemPoolInterface::class, $pool);
            $pool->clear();
        }
        self::ensureKernelShutdown();
    }

    private function seedEntry(User $user, Discussion $discussion): Entry
    {
        $feed = new Feed('https://www.reddit.com/r/PHP/.rss');
        $entry = new Entry(
            $feed,
            't3_1woq4he',
            null,
            'Stack',
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
        );
        $entry->setAuthor(new EntryAuthor('/u/Background_Lie11'));
        $entry->setDiscussion($discussion);

        return $this->subscribedEntry($user, $feed, $entry);
    }

    private function seedSubstackPost(User $user): Entry
    {
        $url = 'https://joe.substack.com/p/one-post';
        $feed = new Feed('https://joe.substack.com/feed');
        $feed->recordTraits($feed->getTraits()->withPlatform(FeedPlatform::Substack));
        $entry = new Entry(
            $feed,
            $url,
            $url,
            'One post',
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
        );

        return $this->subscribedEntry($user, $feed, $entry);
    }

    private function subscribedEntry(User $user, Feed $feed, Entry $entry): Entry
    {
        $feed->setTitle('Seeded');
        $this->entityManager()->persist($feed);
        $this->entityManager()->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));
        $this->entityManager()->persist($entry);
        $this->entityManager()->flush();

        return $entry;
    }

    private static function redditThread(): Discussion
    {
        return Discussion::withCommentsFeed(self::THREAD, self::FEED, CommentsLoad::Auto);
    }

    private function installFetcher(): StubFeedFetcher
    {
        $fetcher = new StubFeedFetcher();
        self::getContainer()->set(FeedFetcherInterface::class, $fetcher);

        return $fetcher;
    }

    private function serveRedditThread(StubFeedFetcher $fetcher): void
    {
        $xml = (string) file_get_contents(__DIR__ . '/../../Fixtures/reddit/thread-comments.atom');
        $fetcher->willReturn(self::FEED, FetchResponseModel::fetched(self::FEED, false, $xml, null, null));
    }

    public function testOkReturnsComments(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('comments-ok@example.com');
        $this->serveRedditThread($this->installFetcher());
        $entry = $this->seedEntry($user, self::redditThread());

        $client->request('GET', '/api/entries/' . $entry->getId() . '/comments', server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertSame(['status', 'comments', 'omitted', 'fetchedAt'], array_keys($body));
        self::assertSame('ok', $body['status']);
        self::assertSame(0, $body['omitted']);
        self::assertIsArray($body['comments']);
        self::assertNotSame([], $body['comments']);
        $firstComment = $body['comments'][0];
        self::assertIsArray($firstComment);
        self::assertSame(
            [
                'author', 'authorHandle', 'authorUrl', 'authorAvatarUrl', 'url', 'publishedAt', 'html',
                'byEntryAuthor', 'depth', 'media', 'linkCard', 'quote', 'score', 'vote', 'post',
            ],
            array_keys($firstComment),
        );
        self::assertIsString($firstComment['publishedAt']);
    }

    public function testThrottledCarriesRetryAfter(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('comments-throttled@example.com');
        $fetcher = $this->installFetcher();
        $fetcher->willThrow(self::FEED, new FeedThrottledException('429', 90));
        $entry = $this->seedEntry($user, self::redditThread());

        $client->request('GET', '/api/entries/' . $entry->getId() . '/comments', server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'throttled', 'retryAfter' => 90], $this->payload($client));
    }

    public function testAFetchFailureIsFailed(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('comments-failed@example.com');
        $fetcher = $this->installFetcher();
        $fetcher->willThrow(self::FEED, new FeedUnreachableException('HTTP 500', statusCode: 500));
        $entry = $this->seedEntry($user, self::redditThread());

        $client->request('GET', '/api/entries/' . $entry->getId() . '/comments', server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'failed'], $this->payload($client));
    }

    public function testTheThirtyFirstRequestInFiveMinutesIsRateLimitedBeforeAnyFetch(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$headers, $user] = $this->bearerAndUser('comments-limited@example.com');
        $fetcher = $this->installFetcher();
        $fetcher->willThrow(self::FEED, new FeedUnreachableException('HTTP 500', statusCode: 500));
        $entry = $this->seedEntry($user, self::redditThread());
        $url = '/api/entries/' . $entry->getId() . '/comments';

        for ($request = 0; $request < 30; ++$request) {
            $client->request('GET', $url, server: $headers);
            self::assertResponseIsSuccessful();
        }
        $client->request('GET', $url, server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertCount(30, $fetcher->fetchedUrls);
    }

    public function testASecondOpenIsAnsweredFromTheCache(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$headers, $user] = $this->bearerAndUser('comments-cached@example.com');
        $fetcher = $this->installFetcher();
        $this->serveRedditThread($fetcher);
        $url = '/api/entries/' . $this->seedEntry($user, self::redditThread())->getId() . '/comments';

        $client->request('GET', $url, server: $headers);
        $first = $this->payload($client);
        $client->request('GET', $url, server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame($first, $this->payload($client));
        self::assertCount(1, $fetcher->fetchedUrls);
    }

    public function testServesStoredCommentHtmlSanitized(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$headers, $user] = $this->bearerAndUser('comments-dirty@example.com');
        $this->serveDirtyComments();
        $entry = $this->seedEntry($user, self::redditThread());

        $client->request('GET', '/api/entries/' . $entry->getId() . '/comments', server: $headers);

        self::assertResponseIsSuccessful();
        $comments = $this->payload($client)['comments'];
        self::assertIsArray($comments);
        $comment = $comments[0];
        self::assertIsArray($comment);
        self::assertSame('<p>hi</p>', $comment['html']);
    }

    private function serveDirtyComments(): void
    {
        $source = new class implements CommentsSourceInterface {
            public function serves(Entry $entry): bool
            {
                return true;
            }

            public function buildAudience(User $user, Entry $entry): CommentsAudienceModel
            {
                return new CommentsAudienceModel('dirty');
            }

            public function fetch(CommentsRequest $request): CommentsAnswerModel
            {
                return CommentsAnswerModel::settled('dirty');
            }

            public function read(CommentsRequest $request, string $answer): CommentsPageModel
            {
                return new CommentsPageModel([
                    new EntryCommentModel(
                        new CommentAuthorModel('Ann'),
                        null,
                        null,
                        '<p id="x">hi</p><script>x()</script>',
                        false,
                    ),
                ]);
            }
        };
        $cache = self::getContainer()->get(CommentsCache::class);
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(CommentsCache::class, $cache);
        self::assertInstanceOf(ClockInterface::class, $clock);
        self::getContainer()->set(CommentsLoader::class, new CommentsLoader([$source], $cache, $clock));
    }

    public function testRefreshFetchesAgain(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$headers, $user] = $this->bearerAndUser('comments-refresh@example.com');
        $fetcher = $this->installFetcher();
        $this->serveRedditThread($fetcher);
        $url = '/api/entries/' . $this->seedEntry($user, self::redditThread())->getId() . '/comments';

        $client->request('GET', $url, server: $headers);
        $client->request('GET', $url . '?refresh=1', server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame('ok', $this->payload($client)['status']);
        self::assertCount(2, $fetcher->fetchedUrls);
    }

    public function testCachedOpensSpendNoBudget(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$headers, $user] = $this->bearerAndUser('comments-budget@example.com');
        $fetcher = $this->installFetcher();
        $this->serveRedditThread($fetcher);
        $url = '/api/entries/' . $this->seedEntry($user, self::redditThread())->getId() . '/comments';

        for ($request = 0; $request < 40; ++$request) {
            $client->request('GET', $url, server: $headers);
            self::assertResponseIsSuccessful();
        }

        self::assertCount(1, $fetcher->fetchedUrls);
    }

    public function testEntryWithoutCommentsFeedIs404(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('comments-nofeed@example.com');
        $this->installFetcher();
        $entry = $this->seedEntry($user, Discussion::fromPageAndFeed(self::THREAD, null, CommentsLoad::Auto));

        $client->request('GET', '/api/entries/' . $entry->getId() . '/comments', server: $headers);

        $this->assertRejected($client, Response::HTTP_NOT_FOUND);
    }

    public function testSomeoneElsesEntryIs404(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('comments-idor@example.com'));
        $stranger = $this->factory()->create('comments-owner@example.com');
        $this->installFetcher();
        $entry = $this->seedEntry($stranger, self::redditThread());

        $client->request('GET', '/api/entries/' . $entry->getId() . '/comments', server: $headers);

        $this->assertRejected($client, Response::HTTP_NOT_FOUND);
    }

    public function testAMastodonPostsRepliesComeFromItsOriginWithoutAnAccount(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, [self::PUBLIC_CONTEXT => self::mastodonContext()]);
        [$headers, $user] = $this->bearerAndUser('comments-mastodon@example.com');

        $client->request('GET', '/api/entries/' . $this->mastodonPostFor($user) . '/comments', server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertSame('ok', $body['status']);
        self::assertSame(0, $body['omitted']);
        self::assertIsArray($body['comments']);
        self::assertSame([0, 0, 1], array_column($body['comments'], 'depth'));
        self::assertSame(
            ['@cy@fosstodon.org', '@ann@hachyderm.io', '@Gargron@mastodon.social'],
            array_column($body['comments'], 'authorHandle'),
        );
        self::assertSame([0, 1, 0], array_map(
            static fn (mixed $media): int => \is_array($media) ? \count($media) : -1,
            array_column($body['comments'], 'media'),
        ));
        $annsComment = $body['comments'][1];
        self::assertIsArray($annsComment);
        $card = $annsComment['linkCard'] ?? null;
        self::assertIsArray($card);
        self::assertSame('https://example.org/review', $card['url']);
        self::assertSame($this->readerTokenFor('https://example.org/review'), $card['readerToken']);
        self::assertSame([self::PUBLIC_CONTEXT], $this->http->requestLines());
    }

    public function testASubstackPostsCommentsComeFromSubstack(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('comments-substack@example.com');
        $fetcher = $this->installFetcher();
        $fixtures = __DIR__ . '/../../Fixtures/substack';
        $fetcher->willReturnBody(
            'https://joe.substack.com/api/v1/posts/one-post',
            (string) file_get_contents($fixtures . '/post.json'),
        );
        $fetcher->willReturnBody(
            'https://joe.substack.com/api/v1/post/4242/comments?all_comments=true&sort=best_first',
            (string) file_get_contents($fixtures . '/post-comments.json'),
        );
        $entry = $this->seedSubstackPost($user);

        $client->request('GET', '/api/entries/' . $entry->getId() . '/comments', server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertSame('ok', $body['status']);
        self::assertIsArray($body['comments']);
        self::assertSame([0, 1, 0], array_column($body['comments'], 'depth'));
    }

    public function testASocialPostsRepliesAreCachedAndRefreshable(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, [self::PUBLIC_CONTEXT => self::mastodonContext()]);
        [$headers, $user] = $this->bearerAndUser('comments-mastodon-cached@example.com');
        $url = '/api/entries/' . $this->mastodonPostFor($user) . '/comments';

        $client->request('GET', $url, server: $headers);
        $first = $this->payload($client);
        $client->request('GET', $url, server: $headers);
        $cached = $this->payload($client);
        $client->request('GET', $url . '?refresh=1', server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame($first, $cached);
        self::assertSame('ok', $this->payload($client)['status']);
        self::assertSame([self::PUBLIC_CONTEXT, self::PUBLIC_CONTEXT], $this->http->requestLines());
    }

    public function testASocialPostsRepliesWinOverItsCommentsFeed(): void
    {
        $client = $this->clientRouting(self::ROUTED_HOSTS, [self::PUBLIC_CONTEXT => self::mastodonContext()]);
        $fetcher = $this->installFetcher();
        $this->serveRedditThread($fetcher);
        [$headers, $user] = $this->bearerAndUser('comments-mastodon-priority@example.com');
        $entryId = $this->mastodonPostWith($user, self::redditThread());

        $client->request('GET', '/api/entries/' . $entryId . '/comments', server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame([self::PUBLIC_CONTEXT], $this->http->requestLines());
        self::assertSame([], $fetcher->fetchedUrls);
    }

    public function testUnauthenticatedIs401(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/entries/1/comments');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function mastodonPostWith(User $user, Discussion $discussion): int
    {
        $post = $this->mastodonPostOf($user);
        $post->setDiscussion($discussion);
        $this->entityManager()->flush();

        return $post->requireId();
    }

    private static function mastodonContext(): MockResponse
    {
        return new MockResponse(
            (string) file_get_contents(__DIR__ . '/../../Fixtures/social/mastodon-context.json'),
        );
    }
}
