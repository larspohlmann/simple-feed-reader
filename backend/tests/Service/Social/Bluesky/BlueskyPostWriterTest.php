<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky;

use App\Entity\LinkCardContent;
use App\Service\Content\LinkCard\Model\PageCardModel;
use App\Service\Content\LinkCard\PageCardReader\PageCardReaderInterface;
use App\Service\Outbound\Image\ImageFitter\ImageFitterInterface;
use App\Service\Outbound\Image\ImageResizer\ImageResizerInterface;
use App\Service\Outbound\Image\Model\ImageCapsModel;
use App\Service\Social\Bluesky\BlueskyExternalEmbeds;
use App\Service\Social\Bluesky\BlueskyFacets;
use App\Service\Social\Bluesky\BlueskyImageEmbeds;
use App\Service\Social\Bluesky\BlueskyPostWriter;
use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Exception\SocialPostTooLongException;
use App\Service\Social\Publishing\Model\EntryThreadModel;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Publishing\Model\PostDraftModel;
use App\Service\Social\Publishing\Model\PostEmbed\LinkEmbedModel;
use App\Service\Social\Publishing\Model\PostEmbed\QuotedPostEmbedModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\Model\PublishedPostModel;
use App\Service\Social\Publishing\Model\VideoAttachmentModel;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Exception\SocialWriteOutcomeUnknownException;
use App\Service\Social\Social\Model\PostContextModel;
use App\Service\Social\Social\Model\PostDeletion;
use App\Service\Social\Social\Model\PostReferenceModel;
use App\Service\Social\Social\Model\SocialPostModel;
use App\Service\Social\Social\SharedPageCards;
use App\Tests\Support\PngImageFactory;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\SocialApiWiring;
use App\Tests\Support\StagesVideoFiles;
use App\Tests\Support\StubFeedFetcher;
use App\Tests\Support\StubGuardedImageDownloader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class BlueskyPostWriterTest extends TestCase
{
    use StagesVideoFiles;

    private const string POST_URI = 'at://did:plc:bob/app.bsky.feed.post/3abc';
    private const string REPLY_URI = 'at://did:plc:alice/app.bsky.feed.post/3rep';
    private const string ROOT_URI = 'at://did:plc:carol/app.bsky.feed.post/3root';
    private const string SESSION = 'POST https://pds.example.test/xrpc/com.atproto.server.createSession';
    private const string CREATE_RECORD = 'POST https://pds.example.test/xrpc/com.atproto.repo.createRecord';
    private const string DELETE_RECORD = 'POST https://pds.example.test/xrpc/com.atproto.repo.deleteRecord';
    private const string GET_RECORD = 'GET https://pds.example.test/xrpc/com.atproto.repo.getRecord';
    private const string ARTICLE_URL = 'https://example.com/article';
    private const string IDEMPOTENCY_KEY = 'composer-key-1';
    private const string UPLOAD_BLOB = 'POST https://pds.example.test/xrpc/com.atproto.repo.uploadBlob';
    private const string GET_POSTS = 'GET https://pds.example.test/xrpc/app.bsky.feed.getPosts';
    private const string GET_PROFILES
        = 'https://public.api.bsky.app/xrpc/app.bsky.actor.getProfiles?actors=did%3Aplc%3Aalice';
    private const string RESOLVE_ANN
        = 'GET https://public.api.bsky.app/xrpc/com.atproto.identity.resolveHandle?handle=ann.bsky.social';

    private ArrayAdapter $postKeyCache;
    private StubFeedFetcher $appView;
    private ImageFitterInterface $fitter;

    protected function setUp(): void
    {
        $this->postKeyCache = new ArrayAdapter();
        $this->appView = new StubFeedFetcher();
        $this->fitter = $this->createStub(ImageFitterInterface::class);
        $this->fitter->method('fitWithin')->willReturnArgument(0);
        $this->appView->willReturnBody(self::GET_PROFILES, (string) json_encode(['profiles' => [[
            'did' => 'did:plc:alice',
            'handle' => 'alice.test',
            'displayName' => 'Alice',
        ]]]));
    }

    public function testPublishesAStandalonePost(): void
    {
        $http = $this->creating();

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            new PublicationModel(new PostDraftModel('Hallo', language: 'de')),
        );

        $record = self::recordSent($http);
        self::assertSame('Hallo', $record['text']);
        self::assertSame(['de'], $record['langs']);
        self::assertArrayNotHasKey('reply', $record);
        self::assertArrayNotHasKey('embed', $record);
    }

    public function testAReplyThatQuotesCarriesBothTheReplyRefsAndTheRecordEmbed(): void
    {
        $http = $this->creating();
        $quoted = SocialPostModel::onBluesky(SocialApiWiring::blueskyAccount(), self::ROOT_URI, 'bafy-root');

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), new PostDraftModel('Both'))->withEmbed(new QuotedPostEmbedModel($quoted)),
        );

        $record = self::recordSent($http);
        self::assertSame([
            'root' => ['uri' => self::POST_URI, 'cid' => 'bafy-post'],
            'parent' => ['uri' => self::POST_URI, 'cid' => 'bafy-post'],
        ], $record['reply']);
        self::assertSame(
            ['$type' => 'app.bsky.embed.record', 'record' => ['uri' => self::ROOT_URI, 'cid' => 'bafy-root']],
            $record['embed'],
        );
    }

    public function testAReplyToATopLevelPostNamesThePostAsRootAndParent(): void
    {
        $http = $this->creating();

        $published = $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), new PostDraftModel('Thanks #news', language: 'de')),
        );

        self::assertSame([
            'repo' => 'did:plc:alice',
            'collection' => 'app.bsky.feed.post',
            'record' => [
                '$type' => 'app.bsky.feed.post',
                'text' => 'Thanks #news',
                'reply' => [
                    'root' => ['uri' => self::POST_URI, 'cid' => 'bafy-post'],
                    'parent' => ['uri' => self::POST_URI, 'cid' => 'bafy-post'],
                ],
                'facets' => [[
                    'index' => ['byteStart' => 7, 'byteEnd' => 12],
                    'features' => [['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'news']],
                ]],
                'langs' => ['de'],
                'createdAt' => '2026-10-13T06:30:00.123Z',
            ],
        ], json_decode($http->requests[1]['body'], true));
        self::assertEquals(
            new PublishedPostModel(self::REPLY_URI, 'https://bsky.app/profile/did:plc:alice/post/3rep'),
            $published,
        );
    }

    public function testAReplyInsideAThreadNamesTheThreadsRoot(): void
    {
        $http = $this->creating();
        $post = self::post()->withPostContext(
            new PostContextModel(threadRoot: new PostReferenceModel(self::ROOT_URI, 'bafy-root')),
        );

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying($post, new PostDraftModel('Yes')),
        );

        $record = self::recordSent($http);
        self::assertSame([
            'root' => ['uri' => self::ROOT_URI, 'cid' => 'bafy-root'],
            'parent' => ['uri' => self::POST_URI, 'cid' => 'bafy-post'],
        ], $record['reply']);
        self::assertArrayNotHasKey('facets', $record);
        self::assertArrayNotHasKey('langs', $record);
    }

    public function testThreeHundredGraphemesFitAndOneMoreIsRefusedBeforeAnyCall(): void
    {
        $http = $this->creating();
        $family = '👨‍👩‍👧';

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), new PostDraftModel(str_repeat($family, 300))),
        );

        $this->expectException(SocialPostTooLongException::class);

        try {
            $this->writer($http)->publish(
                SocialApiWiring::blueskyAccount(),
                self::replying(self::post(), new PostDraftModel(str_repeat($family, 301))),
            );
        } finally {
            self::assertSame([self::SESSION, self::CREATE_RECORD], $http->requestLines());
        }
    }

    public function testAQuoteEmbedsThePostItQuotesAndAnswersNothing(): void
    {
        $http = $this->creating();
        $post = self::post()->withPostContext(
            new PostContextModel(threadRoot: new PostReferenceModel(self::ROOT_URI, 'bafy-root')),
        );

        $published = $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::quoting($post, new PostDraftModel('Look #news', language: 'en')),
        );

        $record = self::recordSent($http);
        self::assertSame(
            ['$type' => 'app.bsky.embed.record', 'record' => ['uri' => self::POST_URI, 'cid' => 'bafy-post']],
            $record['embed'],
        );
        self::assertArrayNotHasKey('reply', $record);
        self::assertSame('Look #news', $record['text']);
        self::assertSame(['en'], $record['langs']);
        self::assertIsArray($record['facets']);
        self::assertCount(1, $record['facets']);
        self::assertSame(self::REPLY_URI, $published->address);
    }

    public function testAQuoteHoldsThreeHundredGraphemesToo(): void
    {
        $this->expectException(SocialPostTooLongException::class);

        $this->writer(new RoutedHttpClient([]))->publish(
            SocialApiWiring::blueskyAccount(),
            self::quoting(self::post(), new PostDraftModel(str_repeat('a', 301))),
        );
    }

    public function testASharedLinkIsAPostWithTheLinksCardAndAnswersNothing(): void
    {
        $http = $this->creating();

        $published = $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::sharing(
                self::ARTICLE_URL,
                new PostDraftModel('Read this #news https://example.com/article', language: 'en'),
            ),
        );

        $record = self::recordSent($http);
        self::assertSame('Read this #news https://example.com/article', $record['text']);
        self::assertSame([
            '$type' => 'app.bsky.embed.external',
            'external' => [
                'uri' => 'https://example.com/article',
                'title' => 'An article',
                'description' => 'A summary',
            ],
        ], $record['embed']);
        self::assertSame(['en'], $record['langs']);
        self::assertIsArray($record['facets']);
        self::assertArrayNotHasKey('reply', $record);
        self::assertSame(self::REPLY_URI, $published->address);
    }

    public function testATooLongSharedLinkIsRefusedBeforeItsPageIsRead(): void
    {
        $pageCards = $this->createMock(PageCardReaderInterface::class);
        $pageCards->expects($this->never())->method('read');

        $this->expectException(SocialPostTooLongException::class);

        $this->writerReadingPagesWith(new RoutedHttpClient([]), $pageCards)
            ->publish(
                SocialApiWiring::blueskyAccount(),
                self::sharing(self::ARTICLE_URL, new PostDraftModel(str_repeat('a', 301))),
            );
    }

    public function testAnAnswerWithoutTheNewPostsUriIsAnUnreachableNetwork(): void
    {
        $http = new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::CREATE_RECORD => new MockResponse('{}'),
        ]);

        $this->expectException(SocialNetworkUnreachableException::class);

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), new PostDraftModel('Hi')),
        );
    }

    public function testAReplyInAThreadAnswersItsComment(): void
    {
        $http = new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::CREATE_RECORD => self::created(),
            self::GET_POSTS . '?uris=' . rawurlencode(self::REPLY_URI) => new MockResponse('{"posts":[]}'),
            self::RESOLVE_ANN => new MockResponse('{"did":"did:plc:ann"}'),
        ]);

        $published = $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), new PostDraftModel('Thanks @ann.bsky.social #news'))
                ->withThread(new EntryThreadModel(self::POST_URI, null)),
        );

        $comment = $published->comment;
        self::assertSame(self::REPLY_URI, $published->address);
        self::assertNotNull($comment);
        self::assertSame('Alice', $comment->author->name);
        self::assertStringContainsString('#news', $comment->html);
        self::assertSame('2026-10-13T06:30:00+00:00', $comment->publishedAt?->format(\DATE_ATOM));
        self::assertFalse($comment->byEntryAuthor);
        self::assertStringContainsString('href="https://bsky.app/profile/did:plc:ann"', $comment->html);
        self::assertSame([self::GET_PROFILES], $this->appView->fetchedUrls);
        self::assertCount(1, array_keys($http->requestLines(), self::RESOLVE_ANN, true));
    }

    public function testAQuoteOrAPostWithoutAThreadIsNeverReadBack(): void
    {
        $http = $this->creating();

        $quote = $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::quoting(self::post(), new PostDraftModel('Look')),
        );
        $reply = $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), new PostDraftModel('Hi')),
        );

        self::assertNull($quote->comment);
        self::assertNull($reply->comment);
        self::assertSame([], $this->appView->fetchedUrls);
        self::assertSame([], array_filter(
            $http->requestLines(),
            static fn (string $line): bool => str_starts_with($line, self::GET_POSTS),
        ));
    }

    public function testAResentReplyThatFindsItsPostStillAnswersItsComment(): void
    {
        $recordKey = $this->rememberedRecordKey();
        $http = new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::getRecordLine($recordKey) => self::recordFound($recordKey),
            self::GET_POSTS . '?uris=' . rawurlencode(self::ownPostUri($recordKey)) => new MockResponse('{"posts":[]}'),
        ]);

        $published = $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), self::keyedDraft())->withThread(new EntryThreadModel(self::POST_URI, null)),
        );

        $comment = $published->comment;
        self::assertSame(self::ownPostUri($recordKey), $published->address);
        self::assertNotNull($comment);
        self::assertSame(self::ownPostUri($recordKey), $comment->post?->address);
        self::assertSame('Hi', strip_tags($comment->html));
        self::assertSame('2026-10-12T09:00:00+00:00', $comment->publishedAt?->format(\DATE_ATOM));
        self::assertNotContains(self::CREATE_RECORD, $http->requestLines());
    }

    public function testDeletingAPostDeletesItsRecordInTheAccountsRepo(): void
    {
        $http = $this->deleting(new MockResponse('{"commit":{"cid":"bafy-commit","rev":"3rev"}}'));

        $deletion = $this->writer($http)->delete(SocialApiWiring::blueskyAccount(), self::REPLY_URI);

        self::assertSame(PostDeletion::Deleted, $deletion);
        self::assertSame(
            ['repo' => 'did:plc:alice', 'collection' => 'app.bsky.feed.post', 'rkey' => '3rep'],
            json_decode($http->requests[1]['body'], true),
        );
    }

    #[DataProvider('goneAnswers')]
    public function testARecordBlueskyNoLongerHasIsReportedGone(MockResponse $answer): void
    {
        $deletion = $this->writer($this->deleting($answer))->delete(SocialApiWiring::blueskyAccount(), self::REPLY_URI);

        self::assertSame(PostDeletion::AlreadyGone, $deletion);
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function goneAnswers(): iterable
    {
        yield 'an answer without a commit' => [new MockResponse('{}')];
        yield 'not found' => [new MockResponse('{}', ['http_code' => Response::HTTP_NOT_FOUND])];
    }

    public function testAnAddressThatNamesNoPostRecordCannotBeDeleted(): void
    {
        $this->expectException(SocialPostRefusedException::class);

        $this->writer(new RoutedHttpClient([]))->delete(SocialApiWiring::blueskyAccount(), 'at://did:plc:alice/x/y');
    }

    public function testFirstSendCreatesUnderTheRememberedKey(): void
    {
        $http = $this->creating();

        $published = $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), self::keyedDraft()),
        );

        $body = self::createRecordBody($http);
        self::assertSame($this->rememberedRecordKey(), $body['rkey']);
        self::assertSame([self::SESSION, self::CREATE_RECORD], $http->requestLines());
        self::assertSame(self::REPLY_URI, $published->address);
    }

    public function testRetryReturnsThePostAlreadyCreated(): void
    {
        $recordKey = $this->rememberedRecordKey();
        $http = new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::getRecordLine($recordKey) => self::recordFound($recordKey),
        ]);

        $published = $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), self::keyedDraft()),
        );

        self::assertEquals(new PublishedPostModel(
            self::ownPostUri($recordKey),
            'https://bsky.app/profile/did:plc:alice/post/' . $recordKey,
        ), $published);
        self::assertSame([self::SESSION, self::getRecordLine($recordKey)], $http->requestLines());
    }

    public function testARetryThatFindsItsSharedPostNeverBuildsTheLinkCard(): void
    {
        $recordKey = $this->rememberedRecordKey();
        $http = new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::getRecordLine($recordKey) => self::recordFound($recordKey),
        ]);
        $pageCards = $this->createMock(PageCardReaderInterface::class);
        $pageCards->expects($this->never())->method('read');

        $published = $this->writerReadingPagesWith($http, $pageCards)->publish(
            SocialApiWiring::blueskyAccount(),
            self::sharing(
                self::ARTICLE_URL,
                new PostDraftModel('Hi @bob.bsky.social', idempotencyKey: self::IDEMPOTENCY_KEY),
            ),
        );

        self::assertSame(self::ownPostUri($recordKey), $published->address);
        self::assertSame([self::SESSION, self::getRecordLine($recordKey)], $http->requestLines());
    }

    public function testRetryCreatesWhenTheFirstAttemptNeverLanded(): void
    {
        $recordKey = $this->rememberedRecordKey();
        $http = new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::getRecordLine($recordKey) => self::recordNotFound(),
            self::CREATE_RECORD => self::created(),
        ]);

        $published = $this->writer($http)
            ->publish(SocialApiWiring::blueskyAccount(), self::sharing(self::ARTICLE_URL, self::keyedDraft()));

        self::assertSame($recordKey, self::createRecordBody($http)['rkey']);
        self::assertSame(self::REPLY_URI, $published->address);
    }

    public function testRaceOnCreateResolvesToTheExistingPost(): void
    {
        $http = RoutedHttpClient::answering(fn (string $method, string $url): MockResponse => match (true) {
            self::SESSION === $method . ' ' . $url => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::CREATE_RECORD === $method . ' ' . $url => self::duplicateRecordKey(),
            default => self::recordFound($this->rememberedRecordKey()),
        });

        $published = $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::quoting(self::post(), self::keyedDraft()),
        );

        $recordKey = $this->rememberedRecordKey();
        self::assertSame(self::ownPostUri($recordKey), $published->address);
        self::assertSame(
            [self::SESSION, self::CREATE_RECORD, self::getRecordLine($recordKey)],
            $http->requestLines(),
        );
    }

    public function testAFailedCreateWithNothingBehindItIsRethrown(): void
    {
        $http = RoutedHttpClient::answering(static fn (string $method, string $url): MockResponse => match (true) {
            self::SESSION === $method . ' ' . $url => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::CREATE_RECORD === $method . ' ' . $url => self::duplicateRecordKey(),
            default => self::recordNotFound(),
        });

        $this->expectException(SocialWriteOutcomeUnknownException::class);
        $this->expectExceptionMessage(
            'Bluesky had trouble with this request, so it may or may not have gone through. '
            . 'Check before trying again.',
        );

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), self::keyedDraft()),
        );
    }

    public function testAnUnknownCreateOutcomeOutlivesALookupBlueskyCannotAnswer(): void
    {
        $http = RoutedHttpClient::answering(static fn (string $method, string $url): MockResponse => match (true) {
            self::SESSION === $method . ' ' . $url => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            default => self::serviceUnavailable(),
        });

        try {
            $this->writer($http)->publish(
                SocialApiWiring::blueskyAccount(),
                self::replying(self::post(), self::keyedDraft()),
            );
            self::fail('The create should have failed.');
        } catch (SocialWriteOutcomeUnknownException $exception) {
            self::assertSame('Bluesky answered 503.', $exception->getPrevious()?->getMessage());
        }

        $getRecord = self::getRecordLine($this->rememberedRecordKey());
        self::assertSame(
            [self::SESSION, self::CREATE_RECORD, $getRecord, $getRecord, $getRecord],
            $http->requestLines(),
        );
    }

    public function testARefusedCreateIsNotLookedUp(): void
    {
        $http = new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::CREATE_RECORD => new MockResponse(
                '{"error":"InvalidRequest","message":"Invalid app.bsky.feed.post record"}',
                ['http_code' => Response::HTTP_BAD_REQUEST],
            ),
        ]);

        $this->expectException(SocialPostRefusedException::class);

        try {
            $this->writer($http)->publish(
                SocialApiWiring::blueskyAccount(),
                self::replying(self::post(), self::keyedDraft()),
            );
        } finally {
            self::assertSame([self::SESSION, self::CREATE_RECORD], $http->requestLines());
        }
    }

    public function testALookupBlueskyCannotAnswerIsAnUnreachableNetwork(): void
    {
        $recordKey = $this->rememberedRecordKey();
        $http = new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::getRecordLine($recordKey) => new MockResponse(
                '{"error":"InvalidRequest","message":"Could not locate record"}',
                ['http_code' => Response::HTTP_BAD_REQUEST],
            ),
        ]);

        $this->expectException(SocialNetworkUnreachableException::class);

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), self::keyedDraft()),
        );
    }

    public function testAFoundRecordWithoutItsAddressIsAnUnreachableNetwork(): void
    {
        $recordKey = $this->rememberedRecordKey();
        $http = new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::getRecordLine($recordKey) => new MockResponse('{}'),
        ]);

        $this->expectException(SocialNetworkUnreachableException::class);

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), self::keyedDraft()),
        );
    }

    public function testWithoutAKeyNothingChanges(): void
    {
        $http = $this->creating();

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), new PostDraftModel('Hi')),
        );

        self::assertArrayNotHasKey('rkey', self::createRecordBody($http));
        self::assertSame([self::SESSION, self::CREATE_RECORD], $http->requestLines());
    }

    public function testAVideoOnALinkPostIsRefused(): void
    {
        $http = new RoutedHttpClient([]);
        $link = self::sharing(self::ARTICLE_URL, new PostDraftModel('L'));

        $this->expectException(SocialMediaRefusedException::class);
        $this->expectExceptionMessage('link takes no files');

        try {
            $this->writer($http)->publish(
                SocialApiWiring::blueskyAccount(),
                $link->withVideo(new VideoAttachmentModel($this->stagedVideo('film'), '')),
            );
        } finally {
            self::assertSame([], $http->requests);
        }
    }

    public function testAVideoOverBlueskysLimitsIsRefusedBeforeAnyCall(): void
    {
        $http = new RoutedHttpClient([]);
        $long = $this->stagedVideo('film', new VideoFactsModel(640, 360, 600_001));

        $this->expectException(SocialMediaRefusedException::class);
        $this->expectExceptionMessage('too long');

        try {
            $this->writer($http)->publish(
                SocialApiWiring::blueskyAccount(),
                new PublicationModel(new PostDraftModel('V'))->withVideo(new VideoAttachmentModel($long, '')),
            );
        } finally {
            self::assertSame([], $http->requests);
        }
    }

    public function testAVideoPostEmbedsItsBlob(): void
    {
        $http = $this->creatingWithVideo();

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            new PublicationModel(new PostDraftModel('Watch'))->withVideo($this->film()),
        );

        self::assertSame([
            '$type' => 'app.bsky.embed.video',
            'video' => self::VIDEO_BLOB,
            'alt' => 'A film',
            'aspectRatio' => ['width' => 640, 'height' => 360],
            'presentation' => 'default',
        ], self::recordSent($http)['embed']);
        self::assertNotContains(self::UPLOAD_BLOB, $http->requestLines());
    }

    public function testAVideoOfUnknownSizeCarriesNoAspectRatio(): void
    {
        $http = $this->creatingWithVideo();
        $video = $this->stagedVideo('film', new VideoFactsModel(null, 360, null));

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            new PublicationModel(new PostDraftModel('Watch'))->withVideo(new VideoAttachmentModel($video, '')),
        );

        $embed = self::recordSent($http)['embed'];
        self::assertIsArray($embed);
        self::assertSame('app.bsky.embed.video', $embed['$type']);
        self::assertArrayNotHasKey('aspectRatio', $embed);
    }

    public function testAReplyCarriesItsVideo(): void
    {
        $http = $this->creatingWithVideo();

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::replying(self::post(), new PostDraftModel('See'))->withVideo($this->film()),
        );

        $record = self::recordSent($http);
        self::assertIsArray($record['reply']);
        self::assertIsArray($record['embed']);
        self::assertSame(self::VIDEO_BLOB, $record['embed']['video']);
    }

    public function testAQuoteCarriesItsVideoBesideTheRecord(): void
    {
        $http = $this->creatingWithVideo();
        $quoted = SocialPostModel::onBluesky(SocialApiWiring::blueskyAccount(), self::ROOT_URI, 'bafy-root');

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::quoting($quoted, new PostDraftModel('Both'))->withVideo($this->film()),
        );

        $embed = self::recordSent($http)['embed'];
        self::assertIsArray($embed);
        self::assertSame('app.bsky.embed.recordWithMedia', $embed['$type']);
        self::assertSame(
            ['$type' => 'app.bsky.embed.record', 'record' => ['uri' => self::ROOT_URI, 'cid' => 'bafy-root']],
            $embed['record'],
        );
        self::assertIsArray($embed['media']);
        self::assertSame('app.bsky.embed.video', $embed['media']['$type']);
        self::assertSame(self::VIDEO_BLOB, $embed['media']['video']);
    }

    private function film(): VideoAttachmentModel
    {
        return new VideoAttachmentModel($this->stagedVideo('film'), 'A film');
    }

    private function rememberedRecordKey(): string
    {
        return SocialApiWiring::blueskyPostKeys($this->postKeyCache)
            ->ensureRecordKey(SocialApiWiring::blueskyAccount(), self::IDEMPOTENCY_KEY)
            ->recordKey;
    }

    private static function replying(SocialPostModel $post, PostDraftModel $draft): PublicationModel
    {
        return new PublicationModel($draft)->withReplyTo($post);
    }

    private static function quoting(SocialPostModel $post, PostDraftModel $draft): PublicationModel
    {
        return new PublicationModel($draft)->withEmbed(new QuotedPostEmbedModel($post));
    }

    private static function sharing(string $url, PostDraftModel $draft): PublicationModel
    {
        return new PublicationModel($draft)->withEmbed(new LinkEmbedModel($url, 'An article'));
    }

    private static function keyedDraft(): PostDraftModel
    {
        return new PostDraftModel('Hi', idempotencyKey: self::IDEMPOTENCY_KEY);
    }

    private static function ownPostUri(string $recordKey): string
    {
        return 'at://did:plc:alice/app.bsky.feed.post/' . $recordKey;
    }

    private static function getRecordLine(string $recordKey): string
    {
        return self::GET_RECORD . '?repo=did%3Aplc%3Aalice&collection=app.bsky.feed.post&rkey=' . $recordKey;
    }

    private static function recordFound(string $recordKey): MockResponse
    {
        return new MockResponse(json_encode(
            ['uri' => self::ownPostUri($recordKey), 'cid' => 'bafy-own', 'value' => [
                '$type' => 'app.bsky.feed.post',
                'text' => 'Hi',
                'createdAt' => '2026-10-12T09:00:00.000Z',
            ]],
            \JSON_THROW_ON_ERROR,
        ));
    }

    private static function recordNotFound(): MockResponse
    {
        return new MockResponse(
            '{"error":"RecordNotFound","message":"Could not locate record"}',
            ['http_code' => Response::HTTP_BAD_REQUEST],
        );
    }

    private static function serviceUnavailable(): MockResponse
    {
        return new MockResponse('{}', ['http_code' => Response::HTTP_SERVICE_UNAVAILABLE]);
    }

    private static function duplicateRecordKey(): MockResponse
    {
        return new MockResponse(
            '{"error":"InternalServerError","message":"Internal Server Error"}',
            ['http_code' => Response::HTTP_INTERNAL_SERVER_ERROR],
        );
    }

    /** @return array<mixed> */
    private static function createRecordBody(RoutedHttpClient $http): array
    {
        foreach ($http->requests as $request) {
            if (self::CREATE_RECORD === $request['method'] . ' ' . $request['url']) {
                $body = json_decode($request['body'], true);
                self::assertIsArray($body);

                return $body;
            }
        }

        self::fail('No record was created.');
    }

    private function deleting(MockResponse $answer): RoutedHttpClient
    {
        return new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::DELETE_RECORD => $answer,
        ]);
    }

    /** @return array<mixed> */
    private static function recordSent(RoutedHttpClient $http): array
    {
        $body = json_decode(array_last($http->requests)['body'] ?? '', true);
        self::assertIsArray($body);
        self::assertIsArray($body['record']);

        return $body['record'];
    }

    private function creating(): RoutedHttpClient
    {
        return new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::CREATE_RECORD => self::created(),
        ]);
    }

    private static function created(): MockResponse
    {
        return new MockResponse(json_encode(['uri' => self::REPLY_URI, 'cid' => 'bafy-rep'], \JSON_THROW_ON_ERROR));
    }

    public function testImagesBecomeAnImagesEmbedWithAltAndAspectRatio(): void
    {
        $http = $this->creatingWithUploads();

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            new PublicationModel(new PostDraftModel('Look'))->withMedia([self::attachment('a', 'A cat')]),
        );

        $record = self::recordSent($http);
        self::assertSame([
            '$type' => 'app.bsky.embed.images',
            'images' => [[
                'image' => self::BLOB,
                'alt' => 'A cat',
                'aspectRatio' => ['width' => 4, 'height' => 3],
            ]],
        ], $record['embed']);
    }

    public function testAQuoteWithImagesBecomesRecordWithMedia(): void
    {
        $http = $this->creatingWithUploads();
        $quoted = SocialPostModel::onBluesky(SocialApiWiring::blueskyAccount(), self::ROOT_URI, 'bafy-root');

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::quoting($quoted, new PostDraftModel('Both'))->withMedia([self::attachment('a', 'A cat')]),
        );

        $embed = self::recordSent($http)['embed'];
        self::assertIsArray($embed);
        self::assertSame('app.bsky.embed.recordWithMedia', $embed['$type']);
        self::assertSame(
            ['$type' => 'app.bsky.embed.record', 'record' => ['uri' => self::ROOT_URI, 'cid' => 'bafy-root']],
            $embed['record'],
        );
        self::assertIsArray($embed['media']);
        self::assertSame('app.bsky.embed.images', $embed['media']['$type']);
    }

    public function testAGifPostIsAVideoEmbedPresentedAsGif(): void
    {
        $http = $this->creatingWithVideo();

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            new PublicationModel(new PostDraftModel('Loop'))->withMedia([self::animatedGif('A loop')]),
        );

        self::assertSame([
            '$type' => 'app.bsky.embed.video',
            'video' => self::VIDEO_BLOB,
            'alt' => 'A loop',
            'aspectRatio' => ['width' => 4, 'height' => 3],
            'presentation' => 'gif',
        ], self::recordSent($http)['embed']);
        self::assertNotContains(self::UPLOAD_BLOB, $http->requestLines());
    }

    public function testAQuoteWithAGifBecomesRecordWithMediaHoldingTheVideo(): void
    {
        $http = $this->creatingWithVideo();
        $quoted = SocialPostModel::onBluesky(SocialApiWiring::blueskyAccount(), self::ROOT_URI, 'bafy-root');

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::quoting($quoted, new PostDraftModel('Both'))->withMedia([self::animatedGif('')]),
        );

        $embed = self::recordSent($http)['embed'];
        self::assertIsArray($embed);
        self::assertSame('app.bsky.embed.recordWithMedia', $embed['$type']);
        self::assertIsArray($embed['media']);
        self::assertSame('app.bsky.embed.video', $embed['media']['$type']);
        self::assertSame('gif', $embed['media']['presentation']);
    }

    public function testAnOversizedImageIsFittedUnderTwoMegabytes(): void
    {
        $http = $this->creatingWithUploads();
        $fitter = $this->createMock(ImageFitterInterface::class);
        $fitter->expects($this->once())->method('fitWithin')
            ->with($this->anything(), $this->callback(
                static fn (ImageCapsModel $caps): bool => 2_000_000 === $caps->maxBytes,
            ))
            ->willReturn(PngImageFactory::bytes(2, 2));
        $this->fitter = $fitter;

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            new PublicationModel(new PostDraftModel('Look'))->withMedia([self::attachment('a', '')]),
        );

        self::assertSame(PngImageFactory::bytes(2, 2), $http->requests[1]['body']);
    }

    public function testAResendThatFindsItsPostUploadsNothing(): void
    {
        $recordKey = $this->rememberedRecordKey();
        $http = new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::getRecordLine($recordKey) => self::recordFound($recordKey),
        ]);

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            new PublicationModel(self::keyedDraft())->withMedia([self::attachment('a', '')]),
        );

        self::assertSame([self::SESSION, self::getRecordLine($recordKey)], $http->requestLines());
    }

    public function testFiveImagesAreRefusedBeforeAnyUpload(): void
    {
        $http = new RoutedHttpClient([]);
        $media = array_map(
            static fn (int $index): MediaAttachmentModel => self::attachment((string) $index, ''),
            range(1, 5),
        );

        $this->expectException(SocialMediaRefusedException::class);

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            new PublicationModel(new PostDraftModel('Too many'))->withMedia($media),
        );
    }

    public function testALinkPostWithImagesIsRefusedInsteadOfDroppingTheCard(): void
    {
        $http = new RoutedHttpClient([]);

        $this->expectException(SocialMediaRefusedException::class);

        $this->writer($http)->publish(
            SocialApiWiring::blueskyAccount(),
            self::sharing(self::ARTICLE_URL, new PostDraftModel('Link'))->withMedia([self::attachment('a', '')]),
        );
    }

    public function testAFailedUploadFailsThePost(): void
    {
        $http = new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::UPLOAD_BLOB => new MockResponse('', ['http_code' => Response::HTTP_INTERNAL_SERVER_ERROR]),
        ]);

        try {
            $this->writer($http)->publish(
                SocialApiWiring::blueskyAccount(),
                new PublicationModel(new PostDraftModel('Look'))->withMedia([self::attachment('a', '')]),
            );
            self::fail('The post must fail.');
        } catch (SocialNetworkUnreachableException) {
            self::assertSame([self::SESSION, self::UPLOAD_BLOB], $http->requestLines());
        }
    }

    private const array BLOB = [
        '$type' => 'blob',
        'ref' => ['$link' => 'bafkrei-image'],
        'mimeType' => 'image/png',
        'size' => 321,
    ];

    private function creatingWithUploads(): RoutedHttpClient
    {
        return new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::UPLOAD_BLOB => new MockResponse(json_encode(['blob' => self::BLOB], \JSON_THROW_ON_ERROR)),
            self::CREATE_RECORD => self::created(),
        ]);
    }

    private const array VIDEO_BLOB = [
        '$type' => 'blob',
        'ref' => ['$link' => 'bafkrei-gif'],
        'mimeType' => 'video/mp4',
    ];

    private function creatingWithVideo(): RoutedHttpClient
    {
        $video = static fn (array $body): MockResponse => new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR));

        return RoutedHttpClient::answering(static fn (string $method, string $url): MockResponse => match (true) {
            self::SESSION === $method . ' ' . $url => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            str_contains($url, 'getServiceAuth') => $video(['token' => 'service-token']),
            str_contains($url, 'startUpload') => $video(
                ['jobId' => 'job-1', 'partSizeBytes' => 100, 'partCount' => 1],
            ),
            str_contains($url, 'uploadPart') => $video([]),
            str_contains($url, 'finishUpload') => $video(['completedJobId' => 'job-1']),
            str_contains($url, 'getJobStatus') => $video(
                ['jobStatus' => ['state' => 'JOB_STATE_COMPLETED', 'blob' => self::VIDEO_BLOB]],
            ),
            self::CREATE_RECORD === $method . ' ' . $url => self::created(),
            default => self::fail('Unrouted request: ' . $method . ' ' . $url),
        });
    }

    private static function animatedGif(string $altText): MediaAttachmentModel
    {
        return new MediaAttachmentModel(new StagedMediaModel(
            'gif',
            1,
            MediaType::Image,
            'image/gif',
            'GIF89aframes',
            4,
            3,
            true,
            'data:image/jpeg;base64,',
        ), $altText);
    }

    private static function attachment(string $id, string $altText): MediaAttachmentModel
    {
        return new MediaAttachmentModel(new StagedMediaModel(
            $id,
            1,
            MediaType::Image,
            'image/png',
            PngImageFactory::bytes(4, 3),
            4,
            3,
            false,
            'data:image/png;base64,',
        ), $altText);
    }

    private function writer(RoutedHttpClient $http): BlueskyPostWriter
    {
        $pageCards = $this->createStub(PageCardReaderInterface::class);
        $pageCards->method('read')->willReturn(new PageCardModel(
            new LinkCardContent(self::ARTICLE_URL, 'An article', 'A summary', null, 'example.com'),
            null,
        ));

        return $this->writerReadingPagesWith($http, $pageCards);
    }

    private function writerReadingPagesWith(
        RoutedHttpClient $http,
        PageCardReaderInterface $pageCards,
    ): BlueskyPostWriter {
        return new BlueskyPostWriter(
            SocialApiWiring::blueskyRecords($http->client()),
            new BlueskyFacets(SocialApiWiring::blueskyIdentityResolver($http->client())),
            new BlueskyExternalEmbeds(
                new SharedPageCards($pageCards, new NullLogger()),
                new StubGuardedImageDownloader(),
                $this->createStub(ImageResizerInterface::class),
                SocialApiWiring::blueskySessions($http->client()),
                new NullLogger(),
            ),
            new BlueskyImageEmbeds(
                SocialApiWiring::blueskySessions($http->client()),
                $this->fitter,
                new MediaUploadMemory(new ArrayAdapter()),
            ),
            SocialApiWiring::blueskyVideoUploads($http->client(), new MockClock('2026-12-20 12:00:00')),
            SocialApiWiring::blueskyPostKeys($this->postKeyCache),
            SocialApiWiring::blueskyPublishedReplies($http->client(), $this->appView),
        );
    }

    private static function post(): SocialPostModel
    {
        return SocialPostModel::onBluesky(SocialApiWiring::blueskyAccount(), self::POST_URI, 'bafy-post');
    }
}
