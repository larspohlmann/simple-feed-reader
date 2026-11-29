<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Mastodon;

use App\Entity\NotificationContext;
use App\Entity\NotificationPostKeys;
use App\Enum\SocialNotificationKind;
use App\Service\Social\Mastodon\MastodonNotificationContextSource;
use App\Service\Social\Mastodon\MastodonStatusLookup;
use App\Service\Social\Mastodon\Support\MastodonStatusKey;
use App\Service\Social\Notification\Model\ContextReferenceModel;
use App\Service\Social\Notification\Model\FetchedNotificationModel;
use App\Tests\Support\NotificationRows;
use App\Tests\Support\ReadsFixtures;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\SocialApiWiring;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class MastodonNotificationContextSourceTest extends TestCase
{
    use ReadsFixtures;

    private const string STATUSES = 'https://mastodon.example/api/v1/statuses?';

    public function testAddsTheAnsweredPostsInOneCall(): void
    {
        $http = new RoutedHttpClient(['GET ' . self::STATUSES . 'id[]=4000' => $this->statuses()]);

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::row('1', '4000'), self::row('2', '4000')],
        );

        self::assertSame([self::STATUSES . 'id[]=4000'], $http->requestedUrls());
        self::assertSame([1, 2], array_keys($subjects));
        self::assertSame('My own post', $subjects['1']->context->answeredExcerpt);
        self::assertSame('My own post', $subjects['2']->context->answeredExcerpt);
        self::assertFalse($subjects['1']->context->onComment);
    }

    public function testAReplyGainsTheAnsweredStatusKey(): void
    {
        $http = new RoutedHttpClient(['GET ' . self::STATUSES . 'id[]=4000' => $this->statuses()]);

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::row('1', '4000')],
        );

        self::assertSame(
            MastodonStatusKey::parseEntryKey('https://mastodon.example/@alice/4000', null)?->keyHash(),
            $subjects['1']->keys->answeredHash,
        );
    }

    public function testAnAnsweredStatusOnAnApAddressCarriesTheKeyOfItsPage(): void
    {
        $answer = new MockResponse((string) json_encode([[
            'id' => '4000',
            'uri' => 'https://mastodon.example/ap/users/1174/statuses/4000',
            'url' => 'https://mastodon.example/@alice/4000',
        ]]));
        $http = new RoutedHttpClient(['GET ' . self::STATUSES . 'id[]=4000' => $answer]);

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::row('1', '4000')],
        );

        self::assertSame(
            MastodonStatusKey::parseEntryKey('https://mastodon.example/@alice/4000', null)?->keyHash(),
            $subjects['1']->keys->answeredHash,
        );
    }

    public function testTheAnsweredKeyIsStoredEvenWhenTheExcerptIsUnchanged(): void
    {
        $answer = new MockResponse((string) json_encode([
            ['id' => '4000', 'uri' => 'https://mastodon.example/users/alice/statuses/4000'],
        ]));
        $http = new RoutedHttpClient(['GET ' . self::STATUSES . 'id[]=4000' => $answer]);
        $row = NotificationRows::fetched(
            '1',
            SocialNotificationKind::Reply,
            new ContextReferenceModel(answeredId: '4000'),
            new NotificationContext(answeredExcerpt: 'Kept'),
        );

        $subjects = $this->source($http)->findSubjects(SocialApiWiring::mastodonAccount(), [$row]);

        self::assertSame('Kept', $subjects['1']->context->answeredExcerpt);
        self::assertNotNull($subjects['1']->keys->answeredHash);
    }

    public function testAnAnsweredStatusWithoutAnAddressLeavesTheKeyEmpty(): void
    {
        $answer = new MockResponse((string) json_encode([['id' => '4000', 'content' => '<p>Mine</p>']]));
        $http = new RoutedHttpClient(['GET ' . self::STATUSES . 'id[]=4000' => $answer]);

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::row('1', '4000')],
        );

        self::assertNull($subjects['1']->keys->answeredHash);
    }

    public function testAPostMissingFromTheAnswerFindsNoContextForItsRow(): void
    {
        $http = new RoutedHttpClient([
            'GET ' . self::STATUSES . 'id[]=4000&id[]=4002' => $this->statuses(),
        ]);
        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::row('1', '4000'), self::row('2', '4002')],
        );

        self::assertSame([1], array_keys($subjects));
        self::assertSame('My own post', $subjects['1']->context->answeredExcerpt);
    }

    public function testAServerWithoutBatchStatusesStoresRepliesWithoutContext(): void
    {
        $http = RoutedHttpClient::answering(
            static fn (): MockResponse => new MockResponse('{"error":"Record not found"}', [
                'http_code' => Response::HTTP_NOT_FOUND,
            ]),
        );

        $subjects = $this->source($http)->findSubjects(SocialApiWiring::mastodonAccount(), [self::row('1', '4000')]);

        self::assertSame([], $subjects);
    }

    public function testATokenWithoutTheStatusesScopeStoresRepliesWithoutContext(): void
    {
        $http = RoutedHttpClient::answering(
            static fn (): MockResponse => new MockResponse(
                '{"error":"This action is outside the authorized scopes"}',
                ['http_code' => Response::HTTP_FORBIDDEN],
            ),
        );

        $subjects = $this->source($http)->findSubjects(SocialApiWiring::mastodonAccount(), [self::row('1', '4000')]);

        self::assertSame([], $subjects);
    }

    public function testChunksOfTwenty(): void
    {
        $http = RoutedHttpClient::answering(static fn (): MockResponse => new MockResponse('[]'));
        $rows = [];
        foreach (range(1, 21) as $number) {
            $rows[] = self::row((string) $number, (string) (4000 + $number));
        }

        $this->source($http)->findSubjects(SocialApiWiring::mastodonAccount(), $rows);

        self::assertCount(2, $http->requests);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function answeredReplies(): iterable
    {
        yield 'a reply of yours with text' => [
            ['id' => '4000', 'content' => '<p>My reply</p>', 'in_reply_to_id' => '3999'],
            'My reply',
        ];
        yield 'a reply of yours without text keeps the excerpt' => [
            ['id' => '4000', 'in_reply_to_id' => '3999'],
            'Kept',
        ];
    }

    /** @param array<string, string> $status */
    #[DataProvider('answeredReplies')]
    public function testAnAnsweredReplyOfYoursIsYourComment(array $status, string $excerpt): void
    {
        $answer = new MockResponse((string) json_encode([$status]));
        $http = new RoutedHttpClient(['GET ' . self::STATUSES . 'id[]=4000' => $answer]);
        $row = NotificationRows::fetched(
            '1',
            SocialNotificationKind::Reply,
            new ContextReferenceModel(answeredId: '4000'),
            new NotificationContext(answeredExcerpt: 'Kept'),
        );

        $subjects = $this->source($http)->findSubjects(SocialApiWiring::mastodonAccount(), [$row]);

        self::assertSame($excerpt, $subjects['1']->context->answeredExcerpt);
        self::assertTrue($subjects['1']->context->onComment);
    }

    public function testEveryAnsweredPostOfEveryChunkIsApplied(): void
    {
        $http = RoutedHttpClient::answering(static function (string $method, string $url): MockResponse {
            preg_match_all('/id\[]=(\d+)/', $url, $ids);

            return new MockResponse((string) json_encode(array_map(
                static fn (string $id): array => ['id' => $id, 'content' => 'Post ' . $id],
                $ids[1],
            )));
        });
        $rows = [];
        foreach (range(1, 21) as $number) {
            $rows[] = self::row((string) $number, (string) (4000 + $number));
        }

        $subjects = $this->source($http)->findSubjects(SocialApiWiring::mastodonAccount(), $rows);

        self::assertSame(range(1, 21), array_keys($subjects));
        self::assertSame('Post 4001', $subjects['1']->context->answeredExcerpt);
        self::assertSame('Post 4002', $subjects['2']->context->answeredExcerpt);
        self::assertSame('Post 4021', $subjects['21']->context->answeredExcerpt);
    }

    public function testAFailedChunkLeavesTheOtherChunksApplied(): void
    {
        $http = RoutedHttpClient::answering(
            static fn (string $method, string $url): MockResponse => str_contains($url, '=4001')
                ? new MockResponse('{}', ['http_code' => Response::HTTP_TOO_MANY_REQUESTS])
                : new MockResponse((string) json_encode([['id' => '4021', 'content' => '<p>Later</p>']])),
        );
        $rows = [];
        foreach (range(1, 21) as $number) {
            $rows[] = self::row((string) $number, (string) (4000 + $number));
        }

        $subjects = $this->source($http)->findSubjects(SocialApiWiring::mastodonAccount(), $rows);

        self::assertSame([21], array_keys($subjects));
        self::assertSame('Later', $subjects['21']->context->answeredExcerpt);
    }

    public function testACommentGainsTheThreadRootKey(): void
    {
        $http = new RoutedHttpClient([self::contextRoute('200') => self::context(['1'])]);
        $row = self::commentRow('1', '200');
        $row = $row->withSubject($row->subject->withKeys(new NotificationPostKeys('post-hash')));

        $subjects = $this->source($http)->findSubjects(SocialApiWiring::mastodonAccount(), [$row]);

        self::assertSame(
            MastodonStatusKey::parseEntryKey('https://nrw.social/users/m/statuses/1', null)?->keyHash(),
            $subjects['1']->keys->rootHash,
        );
        self::assertSame('post-hash', $subjects['1']->keys->postHash);
    }

    public function testTheRootIsTheFirstAncestor(): void
    {
        $http = new RoutedHttpClient([self::contextRoute('200') => self::context(['1', '2'])]);

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::commentRow('1', '200')],
        );

        self::assertSame(self::rootHash('1'), $subjects['1']->keys->rootHash);
    }

    public function testARootOnAnApAddressCarriesTheKeyOfItsPage(): void
    {
        $answer = new MockResponse((string) json_encode(['ancestors' => [[
            'id' => '1',
            'uri' => 'https://other.example/ap/users/1174/statuses/1',
            'url' => 'https://other.example/@m/1',
        ]], 'descendants' => []]));
        $http = new RoutedHttpClient([self::contextRoute('200') => $answer]);

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::commentRow('1', '200')],
        );

        self::assertSame(
            MastodonStatusKey::parseEntryKey('https://other.example/@m/1', null)?->keyHash(),
            $subjects['1']->keys->rootHash,
        );
    }

    public function testAReplyGainsBothTheAnsweredAndTheRootKey(): void
    {
        $http = new RoutedHttpClient([
            'GET ' . self::STATUSES . 'id[]=4000' => self::answeredReplyStatuses(),
            self::contextRoute('200') => self::context(['1']),
        ]);
        $row = NotificationRows::fetched(
            '1',
            SocialNotificationKind::Reply,
            new ContextReferenceModel(answeredId: '4000', threadMemberId: '200'),
        );

        $subjects = $this->source($http)->findSubjects(SocialApiWiring::mastodonAccount(), [$row]);

        self::assertSame(
            MastodonStatusKey::parseEntryKey('https://mastodon.example/@alice/4000', null)?->keyHash(),
            $subjects['1']->keys->answeredHash,
        );
        self::assertSame(self::rootHash('1'), $subjects['1']->keys->rootHash);
    }

    public function testOneContextCallPerThreadMember(): void
    {
        $http = new RoutedHttpClient([self::contextRoute('200') => self::context(['1'])]);

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::commentRow('1', '200'), self::commentRow('2', '200')],
        );

        self::assertSame([self::contextUrl('200')], $http->requestedUrls());
        self::assertSame(self::rootHash('1'), $subjects['1']->keys->rootHash);
        self::assertSame(self::rootHash('1'), $subjects['2']->keys->rootHash);
    }

    public function testNoAncestorsMeansNoRoot(): void
    {
        $http = new RoutedHttpClient([self::contextRoute('200') => self::context([])]);

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::commentRow('1', '200')],
        );

        self::assertSame([], $subjects);
    }

    /** @return iterable<string, array{int}> */
    public static function failedLookups(): iterable
    {
        yield 'not found' => [Response::HTTP_NOT_FOUND];
        yield 'forbidden' => [Response::HTTP_FORBIDDEN];
    }

    #[DataProvider('failedLookups')]
    public function testAFailedContextLookupLeavesTheRowWithoutARoot(int $status): void
    {
        $http = new RoutedHttpClient([
            self::contextRoute('200') => new MockResponse('{}', ['http_code' => $status]),
            self::contextRoute('300') => self::context(['1']),
        ]);

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::commentRow('1', '200'), self::commentRow('2', '300')],
        );

        self::assertSame([2], array_keys($subjects));
        self::assertSame(self::rootHash('1'), $subjects['2']->keys->rootHash);
    }

    public function testThrottlingStopsTheRemainingRootLookups(): void
    {
        $http = new RoutedHttpClient([
            'GET ' . self::STATUSES . 'id[]=4000' => $this->statuses(),
            self::contextRoute('200') => new MockResponse('{}', ['http_code' => Response::HTTP_TOO_MANY_REQUESTS]),
            self::contextRoute('300') => self::context(['1']),
        ]);
        $answering = NotificationRows::fetched(
            '3',
            SocialNotificationKind::Reply,
            new ContextReferenceModel(answeredId: '4000'),
        );

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [$answering, self::commentRow('1', '200'), self::commentRow('2', '300')],
        );

        self::assertSame(
            [self::STATUSES . 'id[]=4000', self::contextUrl('200')],
            $http->requestedUrls(),
        );
        self::assertSame([3], array_keys($subjects));
        self::assertSame('My own post', $subjects['3']->context->answeredExcerpt);
    }

    public function testAReplyToATopLevelPostMakesNoContextCall(): void
    {
        $http = new RoutedHttpClient(['GET ' . self::STATUSES . 'id[]=4000' => $this->statuses()]);
        $row = NotificationRows::fetched(
            '1',
            SocialNotificationKind::Reply,
            new ContextReferenceModel(answeredId: '4000', threadMemberId: '200'),
        );

        $subjects = $this->source($http)->findSubjects(SocialApiWiring::mastodonAccount(), [$row]);

        self::assertSame(['GET ' . self::STATUSES . 'id[]=4000'], $http->requestLines());
        self::assertNotNull($subjects['1']->keys->answeredHash);
        self::assertNull($subjects['1']->keys->rootHash);
    }

    public function testAnUnreachableHostStopsTheRemainingRootLookups(): void
    {
        $http = new RoutedHttpClient([
            self::contextRoute('200') => new MockResponse('{}', ['http_code' => Response::HTTP_SERVICE_UNAVAILABLE]),
            self::contextRoute('300') => self::context(['1']),
        ]);

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::commentRow('1', '200'), self::commentRow('2', '300')],
        );

        self::assertSame([self::contextUrl('200')], array_values(array_unique($http->requestedUrls())));
        self::assertSame([], $subjects);
    }

    public function testAMissingScopeStopsTheRemainingRootLookups(): void
    {
        $http = new RoutedHttpClient([
            self::contextRoute('200') => new MockResponse(
                '{"error":"This action is outside the authorized scopes"}',
                ['http_code' => Response::HTTP_FORBIDDEN],
            ),
            self::contextRoute('300') => self::context(['1']),
        ]);

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [self::commentRow('1', '200'), self::commentRow('2', '300')],
        );

        self::assertSame([self::contextUrl('200')], $http->requestedUrls());
        self::assertSame([], $subjects);
    }

    public function testARowWithoutThreadMemberMakesNoContextCall(): void
    {
        $http = RoutedHttpClient::answering(static fn (): MockResponse => new MockResponse('{}'));

        $subjects = $this->source($http)->findSubjects(
            SocialApiWiring::mastodonAccount(),
            [NotificationRows::fetched('1', SocialNotificationKind::Like)],
        );

        self::assertSame([], $http->requests);
        self::assertSame([], $subjects);
    }

    private static function contextUrl(string $statusId): string
    {
        return 'https://mastodon.example/api/v1/statuses/' . $statusId . '/context';
    }

    private static function contextRoute(string $statusId): string
    {
        return 'GET ' . self::contextUrl($statusId);
    }

    /** @param list<string> $ancestorIds */
    private static function context(array $ancestorIds): MockResponse
    {
        return new MockResponse((string) json_encode([
            'ancestors' => array_map(
                static fn (string $id): array => [
                    'id' => $id,
                    'uri' => 'https://nrw.social/users/m/statuses/' . $id,
                    'url' => 'https://nrw.social/@m/' . $id,
                ],
                $ancestorIds,
            ),
            'descendants' => [],
        ]));
    }

    private static function rootHash(string $ancestorId): ?string
    {
        return MastodonStatusKey::parseEntryKey('https://nrw.social/users/m/statuses/' . $ancestorId, null)?->keyHash();
    }

    private static function commentRow(string $remoteId, string $threadMemberId): FetchedNotificationModel
    {
        return NotificationRows::fetched(
            $remoteId,
            SocialNotificationKind::Like,
            new ContextReferenceModel(threadMemberId: $threadMemberId),
        );
    }

    private static function answeredReplyStatuses(): MockResponse
    {
        return new MockResponse((string) json_encode([[
            'id' => '4000',
            'uri' => 'https://mastodon.example/users/alice/statuses/4000',
            'in_reply_to_id' => '3999',
        ]]));
    }

    private function statuses(): MockResponse
    {
        return new MockResponse(
            $this->fixture('Mastodon/notifications-statuses.json'),
        );
    }

    private static function row(string $remoteId, string $answeredId): FetchedNotificationModel
    {
        return NotificationRows::fetched(
            $remoteId,
            SocialNotificationKind::Reply,
            new ContextReferenceModel(answeredId: $answeredId),
        );
    }

    private function source(RoutedHttpClient $http): MastodonNotificationContextSource
    {
        $mastodon = SocialApiWiring::mastodonAccountApi($http->client());

        return new MastodonNotificationContextSource($mastodon, new MastodonStatusLookup($mastodon));
    }
}
