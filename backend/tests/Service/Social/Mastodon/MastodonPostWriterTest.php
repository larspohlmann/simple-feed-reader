<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Mastodon;

use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Outbound\Fetch\Model\ApiBudgetModel;
use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\ImageFitter\ImageFitterInterface;
use App\Service\Outbound\Image\Model\ImageCapsModel;
use App\Service\Social\Mastodon\MastodonContextReplies;
use App\Service\Social\Mastodon\MastodonMediaUploads;
use App\Service\Social\Mastodon\MastodonPostWriter;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Exception\SocialPostTooLongException;
use App\Service\Social\Publishing\Model\EntryThreadModel;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Publishing\Model\MediaLimitsModel;
use App\Service\Social\Publishing\Model\PostDraftModel;
use App\Service\Social\Publishing\Model\PostEmbed\LinkEmbedModel;
use App\Service\Social\Publishing\Model\PostEmbed\QuotedPostEmbedModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\Model\PublishedPostModel;
use App\Service\Social\Publishing\Model\VideoAttachmentModel;
use App\Service\Social\Social\Exception\SocialNetworkUnavailableException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Exception\SocialTokenScopeMissingException;
use App\Service\Social\Social\Model\PostDeletion;
use App\Service\Social\Social\Model\SocialPostModel;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\PngImageFactory;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialApiWiring;
use App\Tests\Support\StagesVideoFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\MimeTypes;

final class MastodonPostWriterTest extends TestCase
{
    use AssignsEntityIds;
    use StagesVideoFiles;

    private const string MEDIA = 'POST https://mastodon.example/api/v2/media';
    private const string STATUSES = 'POST https://mastodon.example/api/v1/statuses';
    private const string INSTANCE = 'GET https://mastodon.example/api/v2/instance';
    private const int MAX_CHARACTERS = 500;
    private const string GIF_BYTES = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff;";
    private const string REPLY_URI = 'https://mastodon.example/users/alice/statuses/120';
    private const string REPLY_URL = 'https://mastodon.example/@alice/120';
    private const string ENTRY_POST = 'https://mastodon.example/@bob/100';

    private ImageFitterInterface&Stub $fitter;
    private MediaUploadMemory $uploads;
    private MockClock $clock;
    private ArrayAdapter $videoUploads;

    protected function setUp(): void
    {
        $this->fitter = $this->createStub(ImageFitterInterface::class);
        $this->fitter->method('fitWithin')->willReturnArgument(0);
        $this->uploads = new MediaUploadMemory(new ArrayAdapter());
        $this->clock = new MockClock();
        $this->videoUploads = new ArrayAdapter();
    }

    public function testPublishesAStandaloneStatus(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            new PublicationModel(new PostDraftModel('Hallo', visibility: 'unlisted', language: 'de')),
        );

        self::assertSame(
            ['status' => 'Hallo', 'visibility' => 'unlisted', 'language' => 'de'],
            json_decode($http->requests[0]['body'], true),
        );
    }

    public function testAReplyThatQuotesCarriesBothIds(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);
        $quoted = SocialPostModel::onMastodon(SocialAccounts::mastodon(), '111');

        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::replying(self::post(), new PostDraftModel('Both'))->withEmbed(new QuotedPostEmbedModel($quoted)),
        );

        self::assertSame(
            ['status' => 'Both', 'in_reply_to_id' => '110', 'quoted_status_id' => '111'],
            json_decode($http->requests[0]['body'], true),
        );
    }

    public function testAReplyIsAStatusAnsweringTheTargetWithTheComposersChoices(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $published = $this->writer($http)->publish(SocialAccounts::mastodon(), self::replying(
            self::post(),
            new PostDraftModel(
                '@ann Thanks',
                visibility: 'unlisted',
                contentWarning: 'spoilers',
                language: 'de',
                idempotencyKey: 'key-1',
            ),
        ));

        self::assertSame([
            'status' => '@ann Thanks',
            'in_reply_to_id' => '110',
            'visibility' => 'unlisted',
            'spoiler_text' => 'spoilers',
            'language' => 'de',
        ], json_decode($http->requests[0]['body'], true));
        self::assertContains('Idempotency-Key: key-1', $http->requests[0]['headers']);
        self::assertEquals(new PublishedPostModel(self::REPLY_URI, self::REPLY_URL), $published);
    }

    public function testAQuoteIsAStatusQuotingTheTargetWithTheComposersChoices(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $published = $this->writer($http)->publish(SocialAccounts::mastodon(), self::quoting(
            self::post(),
            new PostDraftModel('Worth reading', visibility: 'unlisted', idempotencyKey: 'key-2'),
        ));

        self::assertSame(
            ['status' => 'Worth reading', 'quoted_status_id' => '110', 'visibility' => 'unlisted'],
            json_decode($http->requests[0]['body'], true),
        );
        self::assertContains('Idempotency-Key: key-2', $http->requests[0]['headers']);
        self::assertEquals(new PublishedPostModel(self::REPLY_URI, self::REPLY_URL), $published);
    }

    public function testASharedLinkIsAStatusOfTheDraftAloneAnsweringAndQuotingNothing(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $published = $this->writer($http)->publish(SocialAccounts::mastodon(), self::sharing(
            'https://example.com/article',
            new PostDraftModel(
                'Read this https://example.com/article',
                visibility: 'unlisted',
                language: 'de',
                idempotencyKey: 'key-3',
            ),
        ));

        self::assertSame(
            ['status' => 'Read this https://example.com/article', 'visibility' => 'unlisted', 'language' => 'de'],
            json_decode($http->requests[0]['body'], true),
        );
        self::assertContains('Idempotency-Key: key-3', $http->requests[0]['headers']);
        self::assertEquals(new PublishedPostModel(self::REPLY_URI, self::REPLY_URL), $published);
    }

    public function testShareAppendsTheUrlAfterABlankLine(): void
    {
        self::assertSame("Title\n\nhttps://e.x/a", $this->sharedStatusOf('Title'));
    }

    public function testShareOfBlankTextPostsTheUrlAlone(): void
    {
        self::assertSame('https://e.x/a', $this->sharedStatusOf(''));
        self::assertSame('https://e.x/a', $this->sharedStatusOf("  \n"));
    }

    public function testShareKeepsTextThatAlreadyCarriesTheUrl(): void
    {
        self::assertSame("Title\n\nhttps://e.x/a", $this->sharedStatusOf("Title\n\nhttps://e.x/a"));
    }

    public function testReplyAndQuoteAppendNothing(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::replying(self::post(), new PostDraftModel('Hi')),
        );
        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::quoting(self::post(), new PostDraftModel('Hi')),
        );

        self::assertSame(['status' => 'Hi', 'in_reply_to_id' => '110'], json_decode($http->requests[0]['body'], true));
        self::assertSame(
            ['status' => 'Hi', 'quoted_status_id' => '110'],
            json_decode($http->requests[1]['body'], true),
        );
    }

    public function testAQuoteTheAuthorsPolicyRefusesIsARefusedPost(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => new MockResponse(
            '{"error":"Validation failed: Quoted status is not allowed"}',
            ['http_code' => Response::HTTP_UNPROCESSABLE_ENTITY],
        )]);

        $this->expectException(SocialPostRefusedException::class);

        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::quoting(self::post(), new PostDraftModel('Hi')),
        );
    }

    public function testChoicesTheComposerLeftOpenAreNotSent(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::replying(self::post(), new PostDraftModel('Hi', contentWarning: '')),
        );

        self::assertSame(['status' => 'Hi', 'in_reply_to_id' => '110'], json_decode($http->requests[0]['body'], true));
        self::assertEmpty(array_filter(
            $http->requests[0]['headers'],
            static fn (string $header): bool => str_starts_with($header, 'Idempotency-Key'),
        ));
    }

    public function testAReplyNeedsTheWriteStatusesScope(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => new MockResponse(
            '{"error":"This action is outside the authorized scopes"}',
            ['http_code' => Response::HTTP_FORBIDDEN],
        )]);

        try {
            $this->writer($http)->publish(
                SocialAccounts::mastodon(),
                self::replying(self::post(), new PostDraftModel('Hi')),
            );
            self::fail('A token without the scope cannot reply.');
        } catch (SocialTokenScopeMissingException $exception) {
            self::assertSame('write:statuses', $exception->missingScope);
        }
    }

    public function testAnAnswerWithoutAUriIsAddressedByItsUrl(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => new MockResponse(
            json_encode(['id' => '120', 'url' => self::REPLY_URL], \JSON_THROW_ON_ERROR),
        )]);

        $published = $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::replying(self::post(), new PostDraftModel('Hi')),
        );

        self::assertSame(self::REPLY_URL, $published->address);
    }

    public function testAnAnswerWithoutAnAddressIsAnUnreachableNetwork(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => new MockResponse('{"id":"120"}')]);

        $this->expectException(SocialNetworkUnreachableException::class);

        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::replying(self::post(), new PostDraftModel('Hi')),
        );
    }

    public function testRefusesTextOverTheServersLimitWithoutSending(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        try {
            $this->writer($http)->publish(
                SocialAccounts::mastodon(),
                new PublicationModel(new PostDraftModel(str_repeat('ä', 501))),
            );
            self::fail('A post over the limit is refused.');
        } catch (SocialPostTooLongException $exception) {
            self::assertSame('A Mastodon post on this server holds 500 characters.', $exception->getMessage());
        }

        self::assertSame([], $http->requests);
    }

    public function testTheContentWarningCountsTowardsTheLimit(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $this->expectException(SocialPostTooLongException::class);

        try {
            $this->writer($http)->publish(
                SocialAccounts::mastodon(),
                new PublicationModel(new PostDraftModel(str_repeat('a', 491), contentWarning: 'spoilers!!')),
            );
        } finally {
            self::assertSame([], $http->requests);
        }
    }

    public function testEmojiCountAsOneCharacterEach(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            new PublicationModel(new PostDraftModel(str_repeat('👍🏽', 500))),
        );

        self::assertSame([self::STATUSES], $http->requestLines());
    }

    public function testAnInstanceThatNamesNoLimitLeavesTheLengthToMastodon(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $this->writerOnInstance(
            $http,
            new MockResponse('', ['http_code' => Response::HTTP_BAD_GATEWAY]),
        )->publish(
            SocialAccounts::mastodon(),
            new PublicationModel(new PostDraftModel(str_repeat('a', 900))),
        );

        self::assertSame([self::STATUSES], $http->requestLines());
    }

    public function testTextAtTheServersLimitIsSent(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            new PublicationModel(new PostDraftModel(str_repeat('ä', 500))),
        );

        self::assertSame([self::STATUSES], $http->requestLines());
    }

    public function testLongLinksCountAsTwentyThreeCharacters(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);
        $url = 'https://example.com/' . str_repeat('a', 280);

        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            new PublicationModel(new PostDraftModel(str_repeat('a', 476) . ' ' . $url)),
        );

        self::assertSame([self::STATUSES], $http->requestLines());
    }

    public function testTheLinkAppendedToASharedLinkCountsTowardsTheLimit(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $this->expectException(SocialPostTooLongException::class);

        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::sharing('https://e.x/a', new PostDraftModel(str_repeat('a', 476))),
        );
    }

    public function testAReplyInAThreadAnswersTheStatusAsItsComment(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::publishedWithAuthor()]);

        $published = $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::replying(self::post(), new PostDraftModel('Hi'))
                ->withThread(new EntryThreadModel(self::ENTRY_POST, null)),
        );

        $comment = $published->comment;
        self::assertNotNull($comment);
        self::assertSame('Alice', $comment->author->name);
        self::assertSame('@alice@mastodon.example', $comment->author->handle);
        self::assertSame('https://mastodon.example/@alice', $comment->author->profileUrl);
        self::assertSame('https://mastodon.example/a.png', $comment->author->avatarUrl);
        self::assertStringContainsString('href="https://x.test"', $comment->html);
        self::assertFalse($comment->byEntryAuthor);
    }

    public function testAReplyUnderTheReadersOwnPostIsTheEntryAuthors(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::publishedWithAuthor()]);

        $published = $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::replying(self::post(), new PostDraftModel('Hi'))
                ->withThread(new EntryThreadModel(self::REPLY_URL, null)),
        );

        self::assertTrue($published->comment?->byEntryAuthor);
    }

    public function testAPostOutsideAThreadAnswersNoComment(): void
    {
        $http = new RoutedHttpClient([self::STATUSES => self::publishedWithAuthor()]);

        $published = $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::replying(self::post(), new PostDraftModel('Hi')),
        );

        self::assertNull($published->comment);
    }

    public function testDeletingAStatusReportsWhetherMastodonStillHadIt(): void
    {
        $http = new RoutedHttpClient([
            'DELETE https://mastodon.example/api/v1/statuses/120' => new MockResponse('{}'),
            'DELETE https://mastodon.example/api/v1/statuses/121' => new MockResponse(
                '{}',
                ['http_code' => Response::HTTP_NOT_FOUND],
            ),
        ]);

        self::assertSame(PostDeletion::Deleted, $this->writer($http)->delete(SocialAccounts::mastodon(), '120'));
        self::assertSame(PostDeletion::AlreadyGone, $this->writer($http)->delete(SocialAccounts::mastodon(), '121'));
    }

    private function sharedStatusOf(string $text): string
    {
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $this->writer($http)->publish(
            SocialAccounts::mastodon(),
            self::sharing('https://e.x/a', new PostDraftModel($text)),
        );

        $status = JsonNodeModel::fromValue(json_decode($http->requests[0]['body'], true))->string('status');
        self::assertNotNull($status);

        return $status;
    }

    public function testEachImageIsUploadedWithItsDescription(): void
    {
        $http = new RoutedHttpClient([
            self::MEDIA => self::mediaAnswer('m1'),
            self::STATUSES => self::published(),
        ]);

        $this->writer($http)->publish(
            self::withId(SocialAccounts::mastodon(), 5),
            new PublicationModel(new PostDraftModel('Look'))->withMedia([self::attachment('one', 'A cat')]),
        );

        $upload = $http->requests[0];
        self::assertSame(self::MEDIA, $upload['method'] . ' ' . $upload['url']);
        self::assertStringContainsString('name="description"', $upload['body']);
        self::assertStringContainsString("\r\n\r\nA cat\r\n", $upload['body']);
        self::assertStringContainsString('name="file"; filename="image.png"', $upload['body']);
        self::assertStringContainsString('Content-Type: image/png', $upload['body']);
        self::assertNotEmpty(array_filter(
            $upload['headers'],
            static fn (string $header): bool => str_starts_with(
                $header,
                'Content-Type: multipart/form-data; boundary=',
            ),
        ));
    }

    public function testAnImageWithoutADescriptionSendsNone(): void
    {
        $http = new RoutedHttpClient([
            self::MEDIA => self::mediaAnswer('m1'),
            self::STATUSES => self::published(),
        ]);

        $this->writer($http)->publish(
            self::withId(SocialAccounts::mastodon(), 5),
            new PublicationModel(new PostDraftModel('Look'))->withMedia([self::attachment('one', '')]),
        );

        self::assertStringNotContainsString('name="description"', $http->requests[0]['body']);
    }

    public function testTheStatusCarriesTheMediaIdsInOrder(): void
    {
        $answers = [self::mediaAnswer('m1'), self::mediaAnswer('m2')];
        $http = RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$answers): MockResponse {
                return str_ends_with($url, '/api/v2/media')
                    ? (array_shift($answers) ?? throw new \LogicException('Too many uploads.'))
                    : self::published();
            },
        );

        $this->writer($http)->publish(
            self::withId(SocialAccounts::mastodon(), 5),
            new PublicationModel(new PostDraftModel('Two'))
                ->withMedia([self::attachment('one', 'a'), self::attachment('two', 'b')]),
        );

        self::assertSame(
            ['status' => 'Two', 'media_ids' => ['m1', 'm2']],
            json_decode($http->requests[2]['body'], true),
        );
    }

    public function testAMissingMediaScopeNamesWriteMedia(): void
    {
        $http = new RoutedHttpClient([self::MEDIA => new MockResponse(
            '{"error":"This action is outside the authorized scopes"}',
            ['http_code' => Response::HTTP_FORBIDDEN],
        )]);

        try {
            $this->writer($http)->publish(
                self::withId(SocialAccounts::mastodon(), 5),
                new PublicationModel(new PostDraftModel('Hi'))->withMedia([self::attachment('one', '')]),
            );
            self::fail('A token without write:media cannot attach images.');
        } catch (SocialTokenScopeMissingException $exception) {
            self::assertSame('write:media', $exception->missingScope);
        }
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function unansweredUploads(): iterable
    {
        yield '502' => [new MockResponse('{}', ['http_code' => Response::HTTP_BAD_GATEWAY])];
        yield 'timeout' => [new MockResponse((static function (): \Generator {
            yield '';
        })())];
    }

    #[DataProvider('unansweredUploads')]
    public function testAFailedImageUploadSaysNothingWasSent(MockResponse $answer): void
    {
        $http = new RoutedHttpClient([self::MEDIA => $answer]);

        try {
            $this->writer($http)->publish(
                self::withId(SocialAccounts::mastodon(), 5),
                new PublicationModel(new PostDraftModel('Hi'))->withMedia([self::attachment('one', '')]),
            );
            self::fail('The upload must fail.');
        } catch (SocialNetworkUnreachableException $exception) {
            self::assertSame(SocialNetworkUnavailableException::class, $exception::class);
        }
    }

    public function testAQuoteWithMediaIsRefusedBeforeAnyUpload(): void
    {
        $http = new RoutedHttpClient([]);
        $quoted = SocialPostModel::onMastodon(SocialAccounts::mastodon(), '111');

        $this->expectException(SocialMediaRefusedException::class);
        try {
            $this->writer($http)->publish(
                self::withId(SocialAccounts::mastodon(), 5),
                self::quoting($quoted, new PostDraftModel('Q'))->withMedia([self::attachment('one', '')]),
            );
        } finally {
            self::assertSame([], $http->requests);
        }
    }

    #[DataProvider('publicationsAVideoCannotGoOutWith')]
    public function testAVideoIsRefusedBeforeAnyUpload(PublicationModel $publication, string $reason): void
    {
        $http = new RoutedHttpClient([]);

        $this->expectException(SocialMediaRefusedException::class);
        $this->expectExceptionMessage($reason);
        try {
            $this->writer($http)->publish(
                self::withId(SocialAccounts::mastodon(), 5),
                $publication->withVideo($this->film()),
            );
        } finally {
            self::assertSame([], $http->requests);
        }
    }

    /** @return iterable<string, array{PublicationModel, string}> */
    public static function publicationsAVideoCannotGoOutWith(): iterable
    {
        $quoted = SocialPostModel::onMastodon(SocialAccounts::mastodon(), '111');

        yield 'a quote' => [self::quoting($quoted, new PostDraftModel('Q')), 'quotes another takes no files'];
        yield 'a link' => [self::sharing('https://example.test/a', new PostDraftModel('L')), 'link takes no files'];
    }

    public function testAVideoTheInstanceDoesNotTakeIsRefusedBeforeAnyUpload(): void
    {
        $http = new RoutedHttpClient([]);
        $instance = new MockResponse(
            '{"configuration":{"media_attachments":{"video_size_limit":3}}}',
        );

        $this->expectException(SocialMediaRefusedException::class);
        $this->expectExceptionMessage('This video is too large for this network.');
        try {
            $this->writerOnInstance($http, $instance)->publish(
                self::withId(SocialAccounts::mastodon(), 5),
                new PublicationModel(new PostDraftModel('V'))->withVideo($this->film()),
            );
        } finally {
            self::assertSame([], $http->requests);
        }
    }

    public function testAReplyCarriesTheVideo(): void
    {
        $http = new RoutedHttpClient([self::MEDIA => self::mediaAnswer('v1'), self::STATUSES => self::published()]);

        $this->writer($http)->publish(
            self::withId(SocialAccounts::mastodon(), 5),
            self::replying(self::post(), new PostDraftModel('Hi'))->withVideo($this->film()),
        );

        self::assertSame(
            ['status' => 'Hi', 'in_reply_to_id' => '110', 'media_ids' => ['v1']],
            json_decode($http->requests[1]['body'], true),
        );
    }

    public function testANewPostCarriesTheVideoOnceItIsProcessed(): void
    {
        $polls = [self::processing(), self::ready('v1')];
        $http = RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$polls): MockResponse {
                return match (true) {
                    str_ends_with($url, '/api/v2/media') => self::processingUpload('v1'),
                    str_ends_with($url, '/api/v1/media/v1') => array_shift($polls) ?? self::fail('Too many polls.'),
                    default => self::published(),
                };
            },
        );

        $this->writer($http)->publish(
            self::withId(SocialAccounts::mastodon(), 5),
            new PublicationModel(new PostDraftModel('Film'))->withVideo($this->film()),
        );

        self::assertSame(
            ['status' => 'Film', 'media_ids' => ['v1']],
            json_decode(array_last($http->requests)['body'] ?? '', true),
        );
    }

    public function testASecondPostOfTheSameVideoUploadsItAgain(): void
    {
        $http = new RoutedHttpClient([self::MEDIA => self::mediaAnswer('v1'), self::STATUSES => self::published()]);
        $writer = $this->writer($http);
        $account = self::withId(SocialAccounts::mastodon(), 5);
        $publication = new PublicationModel(new PostDraftModel('Again'))->withVideo($this->film());

        $writer->publish($account, $publication);
        $writer->publish($account, $publication);

        self::assertCount(2, array_keys($http->requestLines(), self::MEDIA, true));
    }

    public function testAStatusMastodonRefusesDropsTheUploadedVideo(): void
    {
        $statuses = [
            new MockResponse('{"error":"Media not found"}', ['http_code' => Response::HTTP_UNPROCESSABLE_ENTITY]),
            self::published(),
        ];
        $http = self::instanceAnswering($statuses);
        $writer = $this->writer($http);
        $account = self::withId(SocialAccounts::mastodon(), 5);
        $publication = new PublicationModel(new PostDraftModel('Film'))->withVideo($this->film());

        try {
            $writer->publish($account, $publication);
            self::fail('The status must be refused.');
        } catch (SocialPostRefusedException) {
        }
        $writer->publish($account, $publication);

        self::assertCount(2, array_keys($http->requestLines(), self::MEDIA, true));
    }

    /** @return iterable<string, array{'video'|'gif'}> */
    public static function filesMastodonProcesses(): iterable
    {
        yield 'video' => ['video'];
        yield 'gif' => ['gif'];
    }

    /** Mastodon no longer serves a media once a status holds it, so a processed one is never asked about again. */
    #[DataProvider('filesMastodonProcesses')]
    public function testAResendAfterALostStatusAnswerGoesStraightToTheStatus(string $file): void
    {
        $statuses = [new MockResponse('', ['http_code' => Response::HTTP_BAD_GATEWAY]), self::published()];
        $polls = [self::ready('v1')];
        $http = RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$statuses, &$polls): MockResponse {
                return match (true) {
                    str_ends_with($url, '/api/v2/media') => self::processingUpload('v1'),
                    str_ends_with($url, '/api/v1/media/v1') => array_shift($polls) ?? self::fail('Polled again.'),
                    default => array_shift($statuses) ?? self::fail('Too many statuses.'),
                };
            },
        );
        $writer = $this->writer($http);
        $account = self::withId(SocialAccounts::mastodon(), 5);
        $post = new PublicationModel(new PostDraftModel('Film', idempotencyKey: 'key-7'));
        $publication = 'video' === $file
            ? $post->withVideo($this->film())
            : $post->withMedia([self::animatedAttachment('gif')]);

        try {
            $writer->publish($account, $publication);
            self::fail('The first status should fail.');
        } catch (SocialNetworkUnreachableException) {
        }
        $writer->publish($account, $publication);

        self::assertSame(
            [self::MEDIA, 'GET https://mastodon.example/api/v1/media/v1', self::STATUSES, self::STATUSES],
            $http->requestLines(),
        );
        self::assertContains('Idempotency-Key: key-7', $http->requests[2]['headers']);
        self::assertContains('Idempotency-Key: key-7', $http->requests[3]['headers']);
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function refusedPolls(): iterable
    {
        yield 'processing failed' => [Response::HTTP_UNPROCESSABLE_ENTITY, '{"error":"Bad frames"}', 'Bad frames'];
        yield 'forbidden' => [Response::HTTP_FORBIDDEN, '{"error":"No"}', 'Mastodon refused this file.'];
    }

    #[DataProvider('refusedPolls')]
    public function testAGifRefusedWhileProcessingSaysWhyAndIsUploadedAnew(
        int $status,
        string $body,
        string $reason,
    ): void {
        $http = RoutedHttpClient::answering(
            static fn (string $method, string $url): MockResponse => str_ends_with($url, '/api/v2/media')
                ? self::processingUpload('g1')
                : new MockResponse($body, ['http_code' => $status]),
        );
        $writer = $this->writer($http);
        $account = self::withId(SocialAccounts::mastodon(), 5);
        $publication = new PublicationModel(new PostDraftModel('Look'))->withMedia([self::animatedAttachment('gif')]);

        foreach (['first', 'second'] as $send) {
            try {
                $writer->publish($account, $publication);
                self::fail('The ' . $send . ' send must be refused.');
            } catch (\RuntimeException $exception) {
                self::assertInstanceOf(SocialMediaRefusedException::class, $exception);
                self::assertSame($reason, $exception->getMessage());
            }
        }

        self::assertCount(2, array_keys($http->requestLines(), self::MEDIA, true));
    }

    public function testAnImageOverTheInstanceCapIsFitted(): void
    {
        $fitter = $this->createMock(ImageFitterInterface::class);
        $fitter->expects($this->once())->method('fitWithin')
            ->with($this->anything(), $this->callback(
                static fn (ImageCapsModel $caps): bool => 16_777_216 === $caps->maxBytes,
            ))
            ->willReturn("\xFF\xD8\xFF\xE0fitted");
        $this->fitter = $fitter;
        $http = new RoutedHttpClient([
            self::MEDIA => self::mediaAnswer('m1'),
            self::STATUSES => self::published(),
        ]);

        $this->writer($http)->publish(
            self::withId(SocialAccounts::mastodon(), 5),
            new PublicationModel(new PostDraftModel('Big'))->withMedia([self::attachment('one', '')]),
        );

        self::assertStringContainsString('filename="image.jpg"', $http->requests[0]['body']);
        self::assertStringContainsString('Content-Type: image/jpeg', $http->requests[0]['body']);
    }

    public function testAnImageTheFitterCannotFitIsRefused(): void
    {
        $fitter = $this->createStub(ImageFitterInterface::class);
        $fitter->method('fitWithin')->willThrowException(new ImageProcessingException('broken'));
        $this->fitter = $fitter;

        $this->expectException(SocialMediaRefusedException::class);
        $this->writer(new RoutedHttpClient([]))->publish(
            self::withId(SocialAccounts::mastodon(), 5),
            new PublicationModel(new PostDraftModel('Bad'))->withMedia([self::attachment('one', '')]),
        );
    }

    public function testARetryAfterAStatusFailureUploadsNothingAgain(): void
    {
        $statusAnswers = [new MockResponse('', ['http_code' => Response::HTTP_BAD_GATEWAY]), self::published()];
        $http = RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$statusAnswers): MockResponse {
                return str_ends_with($url, '/api/v2/media')
                    ? self::mediaAnswer('m1')
                    : (array_shift($statusAnswers) ?? throw new \LogicException('Too many statuses.'));
            },
        );
        $writer = $this->writer($http);
        $account = self::withId(SocialAccounts::mastodon(), 5);
        $publication = new PublicationModel(new PostDraftModel('Retry'))->withMedia([self::attachment('one', '')]);

        try {
            $writer->publish($account, $publication);
            self::fail('The first status should fail.');
        } catch (SocialNetworkUnreachableException) {
        }
        $writer->publish($account, $publication);

        $uploads = array_filter(
            $http->requests,
            static fn (array $request): bool => str_ends_with($request['url'], '/api/v2/media'),
        );
        self::assertCount(1, $uploads);
    }

    public function testARetryWithChangedAltTextUploadsTheImageAgainWithTheNewDescription(): void
    {
        $statusAnswers = [new MockResponse('', ['http_code' => Response::HTTP_BAD_GATEWAY]), self::published()];
        $mediaIds = ['m1', 'm2'];
        $http = RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$statusAnswers, &$mediaIds): MockResponse {
                return str_ends_with($url, '/api/v2/media')
                    ? self::mediaAnswer(array_shift($mediaIds) ?? throw new \LogicException('Too many uploads.'))
                    : (array_shift($statusAnswers) ?? throw new \LogicException('Too many statuses.'));
            },
        );
        $writer = $this->writer($http);
        $account = self::withId(SocialAccounts::mastodon(), 5);
        $draft = new PostDraftModel('Retry');

        try {
            $writer->publish($account, new PublicationModel($draft)->withMedia([self::attachment('one', 'A dog')]));
            self::fail('The first status should fail.');
        } catch (SocialNetworkUnreachableException) {
        }
        $writer->publish($account, new PublicationModel($draft)->withMedia([self::attachment('one', 'A cat')]));

        self::assertStringContainsString("\r\n\r\nA cat\r\n", $http->requests[2]['body']);
        self::assertSame(['status' => 'Retry', 'media_ids' => ['m2']], json_decode($http->requests[3]['body'], true));
    }

    public function testASecondPostOfTheSameImageUploadsItAgain(): void
    {
        $mediaIds = ['m1', 'm2'];
        $http = RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$mediaIds): MockResponse {
                return str_ends_with($url, '/api/v2/media')
                    ? self::mediaAnswer(array_shift($mediaIds) ?? throw new \LogicException('Too many uploads.'))
                    : self::published();
            },
        );
        $writer = $this->writer($http);
        $account = self::withId(SocialAccounts::mastodon(), 5);
        $publication = new PublicationModel(new PostDraftModel('Again'))->withMedia([self::attachment('one', '')]);

        $writer->publish($account, $publication);
        $writer->publish($account, $publication);

        self::assertSame(['status' => 'Again', 'media_ids' => ['m2']], json_decode($http->requests[3]['body'], true));
    }

    public function testAnUploadWaitsLongerThanAStandardRequest(): void
    {
        $timeouts = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;

            return self::mediaAnswer('m1');
        });
        $uploads = $this->mediaUploads($client);

        $uploads->uploadAll(
            self::withId(SocialAccounts::mastodon(), 5),
            [self::attachment('one', '')],
            new MediaLimitsModel(4, ['image/png'], 16_777_216, null, null, false, 16_777_216),
        );

        self::assertGreaterThan(ApiBudgetModel::STANDARD_TIMEOUT_SECONDS, $timeouts[0]);
    }

    public function testAnUploadAnswerWithoutAnIdIsNotRemembered(): void
    {
        $answers = [new MockResponse('{}'), self::mediaAnswer('m1')];
        $http = RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$answers): MockResponse {
                return str_ends_with($url, '/api/v2/media')
                    ? (array_shift($answers) ?? throw new \LogicException('Too many uploads.'))
                    : self::published();
            },
        );
        $writer = $this->writer($http);
        $account = self::withId(SocialAccounts::mastodon(), 5);
        $publication = new PublicationModel(new PostDraftModel('Hi'))->withMedia([self::attachment('one', '')]);

        try {
            $writer->publish($account, $publication);
            self::fail('An upload without an id should fail.');
        } catch (SocialNetworkUnreachableException) {
        }
        $writer->publish($account, $publication);

        self::assertSame(
            ['status' => 'Hi', 'media_ids' => ['m1']],
            json_decode($http->requests[2]['body'], true),
        );
    }

    public function testALinkPostWithMediaIsRefusedBeforeAnyUpload(): void
    {
        $http = new RoutedHttpClient([]);

        $this->expectException(SocialMediaRefusedException::class);
        try {
            $this->writer($http)->publish(
                self::withId(SocialAccounts::mastodon(), 5),
                self::sharing('https://example.test/a', new PostDraftModel('Link'))
                    ->withMedia([self::attachment('one', '')]),
            );
        } finally {
            self::assertSame([], $http->requests);
        }
    }

    public function testAPostWithImagesStillSendsItsIdempotencyKey(): void
    {
        $http = new RoutedHttpClient([
            self::MEDIA => self::mediaAnswer('m1'),
            self::STATUSES => self::published(),
        ]);

        $this->writer($http)->publish(
            self::withId(SocialAccounts::mastodon(), 5),
            new PublicationModel(new PostDraftModel('Look', idempotencyKey: 'key-9'))
                ->withMedia([self::attachment('one', '')]),
        );

        self::assertContains('Idempotency-Key: key-9', $http->requests[1]['headers']);
        self::assertNotContains('Idempotency-Key: key-9', $http->requests[0]['headers']);
    }

    public function testAReferenceWithoutAnIdStopsThePostBeforeTheStatus(): void
    {
        $account = self::withId(SocialAccounts::mastodon(), 5);
        $cache = new ArrayAdapter();
        $key = '5.' . hash('xxh128', self::attachment('two', '')->uploadKey());
        $cache->save($cache->getItem($key)->set(['unknown' => 'x']));
        $this->uploads = new MediaUploadMemory($cache);
        $http = new RoutedHttpClient([self::MEDIA => self::mediaAnswer('m1')]);

        try {
            $this->writer($http)->publish(
                $account,
                new PublicationModel(new PostDraftModel('Two'))
                    ->withMedia([self::attachment('one', ''), self::attachment('two', '')]),
            );
            self::fail('A remembered reference without an id must stop the post.');
        } catch (SocialNetworkUnreachableException) {
        }

        self::assertNotContains(self::STATUSES, $http->requestLines());
    }

    public function testARememberedReferenceWithoutAProcessingFlagIsNotPolled(): void
    {
        $account = self::withId(SocialAccounts::mastodon(), 5);
        $cache = new ArrayAdapter();
        $key = '5.' . hash('xxh128', self::animatedAttachment('gif')->uploadKey());
        $cache->save($cache->getItem($key)->set(['id' => 'g1']));
        $this->uploads = new MediaUploadMemory($cache);
        $http = new RoutedHttpClient([self::STATUSES => self::published()]);

        $this->writer($http)->publish(
            $account,
            new PublicationModel(new PostDraftModel('Look'))->withMedia([self::animatedAttachment('gif')]),
        );

        self::assertSame([self::STATUSES], $http->requestLines());
    }

    public function testAGifIsPolledUntilReady(): void
    {
        $polls = [self::processing(), self::processing(), self::ready('g1')];
        $http = RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$polls): MockResponse {
                return match (true) {
                    str_ends_with($url, '/api/v2/media') => self::processingUpload('g1'),
                    str_ends_with($url, '/api/v1/media/g1') => array_shift($polls)
                        ?? throw new \LogicException('Too many polls.'),
                    default => self::published(),
                };
            },
        );

        $this->writer($http)->publish(
            self::withId(SocialAccounts::mastodon(), 5),
            new PublicationModel(new PostDraftModel('Look'))->withMedia([self::animatedAttachment('gif')]),
        );

        self::assertSame(
            [
                self::MEDIA,
                'GET https://mastodon.example/api/v1/media/g1',
                'GET https://mastodon.example/api/v1/media/g1',
                'GET https://mastodon.example/api/v1/media/g1',
                self::STATUSES,
            ],
            $http->requestLines(),
        );
        self::assertSame(
            ['status' => 'Look', 'media_ids' => ['g1']],
            json_decode($http->requests[4]['body'], true),
        );
    }

    public function testStillProcessingAfterThirtySecondsFailsTheLane(): void
    {
        $http = RoutedHttpClient::answering(
            static fn (string $method, string $url): MockResponse => str_ends_with($url, '/api/v2/media')
                ? self::processingUpload('g1')
                : self::processing(),
        );
        try {
            $this->writer($http)->publish(
                self::withId(SocialAccounts::mastodon(), 5),
                new PublicationModel(new PostDraftModel('Look'))->withMedia([self::animatedAttachment('gif')]),
            );
            self::fail('A gif that never finishes must fail the lane.');
        } catch (MediaStillProcessingException) {
        }

        self::assertCount(32, $http->requests);
        self::assertNotContains(self::STATUSES, $http->requestLines());
    }

    public function testARetryPollsTheSameMediaWithoutUploading(): void
    {
        $polls = [...array_fill(0, 31, self::processing()), self::ready('g1')];
        $http = RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$polls): MockResponse {
                return match (true) {
                    str_ends_with($url, '/api/v2/media') => self::processingUpload('g1'),
                    str_ends_with($url, '/api/v1/media/g1') => array_shift($polls)
                        ?? throw new \LogicException('Too many polls.'),
                    default => self::published(),
                };
            },
        );
        $writer = $this->writer($http);
        $account = self::withId(SocialAccounts::mastodon(), 5);
        $publication = new PublicationModel(new PostDraftModel('Look'))->withMedia([self::animatedAttachment('gif')]);

        try {
            $writer->publish($account, $publication);
            self::fail('The first attempt should time out.');
        } catch (MediaStillProcessingException) {
        }
        $writer->publish($account, $publication);

        self::assertCount(1, array_keys($http->requestLines(), self::MEDIA, true));
        self::assertSame(
            ['status' => 'Look', 'media_ids' => ['g1']],
            json_decode($http->requests[\count($http->requests) - 1]['body'], true),
        );
    }

    public function testAnAnimatedGifIsUploadedUnchangedAndNeverFitted(): void
    {
        $fitter = $this->createMock(ImageFitterInterface::class);
        $fitter->expects($this->never())->method('fitWithin');
        $this->fitter = $fitter;
        $http = new RoutedHttpClient([
            self::MEDIA => self::mediaAnswer('g1'),
            self::STATUSES => self::published(),
        ]);

        $this->writer($http)->publish(
            self::withId(SocialAccounts::mastodon(), 5),
            new PublicationModel(new PostDraftModel('Look'))->withMedia([self::animatedAttachment('gif')]),
        );

        self::assertStringContainsString('name="file"; filename="image.gif"', $http->requests[0]['body']);
        self::assertStringContainsString('Content-Type: image/gif', $http->requests[0]['body']);
        self::assertStringContainsString(self::GIF_BYTES, $http->requests[0]['body']);
        self::assertCount(2, $http->requests);
    }

    /** @param list<MockResponse> $statuses answered in turn; every upload succeeds */
    private static function instanceAnswering(array $statuses): RoutedHttpClient
    {
        return RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$statuses): MockResponse {
                return str_ends_with($url, '/api/v2/media')
                    ? self::mediaAnswer('v1')
                    : (array_shift($statuses) ?? self::fail('Too many statuses.'));
            },
        );
    }

    private function film(): VideoAttachmentModel
    {
        return new VideoAttachmentModel($this->stagedVideo('film'), 'A film');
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

    private static function processingUpload(string $id): MockResponse
    {
        return new MockResponse(
            json_encode(['id' => $id, 'url' => null], \JSON_THROW_ON_ERROR),
            ['http_code' => Response::HTTP_ACCEPTED],
        );
    }

    private static function processing(): MockResponse
    {
        return new MockResponse('{"id":"g1","url":null}', ['http_code' => Response::HTTP_PARTIAL_CONTENT]);
    }

    private static function ready(string $id): MockResponse
    {
        return new MockResponse(json_encode(['id' => $id, 'url' => 'https://x.test/g.mp4'], \JSON_THROW_ON_ERROR));
    }

    private static function animatedAttachment(string $id): MediaAttachmentModel
    {
        return new MediaAttachmentModel(new StagedMediaModel(
            $id,
            1,
            MediaType::Image,
            'image/gif',
            self::GIF_BYTES,
            4,
            3,
            true,
            'data:image/gif;base64,',
        ), '');
    }

    private static function mediaAnswer(string $id): MockResponse
    {
        return new MockResponse(json_encode(['id' => $id], \JSON_THROW_ON_ERROR));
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

    private function writer(RoutedHttpClient $http): MastodonPostWriter
    {
        return $this->writerOnInstance($http, new MockResponse(json_encode(
            ['configuration' => ['statuses' => ['max_characters' => self::MAX_CHARACTERS]]],
            \JSON_THROW_ON_ERROR,
        )));
    }

    private function writerOnInstance(RoutedHttpClient $http, MockResponse $instance): MastodonPostWriter
    {
        return new MastodonPostWriter(
            SocialApiWiring::mastodonAccountApi($http->client()),
            SocialApiWiring::mastodonInstanceConfiguration(
                (new RoutedHttpClient([self::INSTANCE => $instance]))->client(),
            ),
            new MastodonContextReplies(SocialApiWiring::commentBodyRenderer()),
            $this->mediaUploads($http->client()),
            SocialApiWiring::mastodonVideoUploads($http->client(), $this->clock, $this->videoUploads),
        );
    }

    private function mediaUploads(MockHttpClient $http): MastodonMediaUploads
    {
        return new MastodonMediaUploads(
            SocialApiWiring::mastodonUploadedMedia($http, $this->clock, $this->uploads),
            $this->fitter,
            new MimeTypes(),
        );
    }

    private static function post(): SocialPostModel
    {
        return SocialPostModel::onMastodon(SocialAccounts::mastodon(), '110');
    }

    private static function publishedWithAuthor(): MockResponse
    {
        return new MockResponse(json_encode([
            'id' => '120',
            'uri' => self::REPLY_URI,
            'url' => self::REPLY_URL,
            'created_at' => '2026-01-02T03:04:05.000Z',
            'content' => '<p>Hi <a href="https://x.test">x</a></p>',
            'account' => [
                'acct' => 'alice',
                'display_name' => 'Alice',
                'url' => 'https://mastodon.example/@alice',
                'avatar' => 'https://mastodon.example/a.png',
            ],
        ], \JSON_THROW_ON_ERROR));
    }

    private static function published(): MockResponse
    {
        return new MockResponse(
            json_encode(['id' => '120', 'uri' => self::REPLY_URI, 'url' => self::REPLY_URL], \JSON_THROW_ON_ERROR),
        );
    }
}
