<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Service\Social\Mastodon\MastodonVideoUploads;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Model\VideoAttachmentModel;
use App\Service\Social\Social\Exception\SocialNetworkUnavailableException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\SocialApiWiring;
use App\Tests\Support\StagesVideoFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class MastodonVideoUploadsTest extends TestCase
{
    use AssignsEntityIds;
    use StagesVideoFiles;

    private const string MEDIA = 'POST https://mastodon.example/api/v2/media';
    private const string POLL = 'GET https://mastodon.example/api/v1/media/v1';

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
    }

    public function testAVideoIsStreamedWithItsLengthAndDescription(): void
    {
        $http = new RoutedHttpClient([self::MEDIA => self::uploaded('v1')]);

        $id = $this->uploads($http)->ensureUploaded(self::account(), $this->film('filmfilm', 'A film'));

        self::assertSame('v1', $id);
        $upload = $http->requests[0];
        self::assertStringContainsString('name="file"; filename="video.mp4"', $upload['body']);
        self::assertStringContainsString('Content-Type: video/mp4', $upload['body']);
        self::assertStringContainsString("\r\n\r\nfilmfilm\r\n", $upload['body']);
        self::assertStringContainsString("\r\n\r\nA film\r\n", $upload['body']);
        self::assertContains('Content-Length: ' . \strlen($upload['body']), $upload['headers']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function videoTypes(): iterable
    {
        yield 'mp4' => ['video/mp4', 'video.mp4'];
        yield 'quicktime' => ['video/quicktime', 'video.mov'];
        yield 'webm' => ['video/webm', 'video.webm'];
    }

    #[DataProvider('videoTypes')]
    public function testTheFileNameCarriesTheExtensionOfTheType(string $mimeType, string $fileName): void
    {
        $http = new RoutedHttpClient([self::MEDIA => self::uploaded('v1')]);
        $film = $this->stagedVideo('film');
        $video = new StagedVideoModel('clip', 1, $mimeType, $film->path, 4, $film->facts);

        $this->uploads($http)->ensureUploaded(self::account(), new VideoAttachmentModel($video, ''));

        self::assertStringContainsString('filename="' . $fileName . '"', $http->requests[0]['body']);
        self::assertStringContainsString('Content-Type: ' . $mimeType, $http->requests[0]['body']);
        self::assertStringNotContainsString('name="description"', $http->requests[0]['body']);
    }

    public function testTheTransferMayTakeThreeMinutes(): void
    {
        $limits = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$limits) {
            $limits = [$options['timeout'] ?? null, $options['max_duration'] ?? null];

            return self::uploaded('v1');
        });

        $this->uploadsOver($client)->ensureUploaded(self::account(), $this->film('film'));

        self::assertSame([180.0, 180.0], $limits);
    }

    public function testAProcessingVideoIsAwaited(): void
    {
        $polls = [self::partial(), self::uploaded('v1')];
        $http = self::processingInstance($polls);

        $this->uploads($http)->ensureUploaded(self::account(), $this->film('film'));

        self::assertSame([self::MEDIA, self::POLL, self::POLL], $http->requestLines());
    }

    public function testAResentPostDoesNotUploadAgain(): void
    {
        $http = new RoutedHttpClient([self::MEDIA => self::uploaded('v1')]);
        $uploads = $this->uploads($http);
        $video = $this->film('film', 'A film');

        $uploads->ensureUploaded(self::account(), $video);

        self::assertSame('v1', $uploads->ensureUploaded(self::account(), $video));
        self::assertCount(1, $http->requests);
    }

    public function testAChangedDescriptionUploadsTheVideoAgain(): void
    {
        $http = new RoutedHttpClient([self::MEDIA => self::uploaded('v1')]);
        $uploads = $this->uploads($http);
        $video = $this->stagedVideo('film');

        $uploads->ensureUploaded(self::account(), new VideoAttachmentModel($video, 'A film'));
        $uploads->ensureUploaded(self::account(), new VideoAttachmentModel($video, 'A better word'));

        self::assertCount(2, $http->requests);
    }

    public function testAForgottenVideoIsUploadedAgain(): void
    {
        $http = new RoutedHttpClient([self::MEDIA => self::uploaded('v1')]);
        $uploads = $this->uploads($http);
        $video = $this->film('film');

        $uploads->ensureUploaded(self::account(), $video);
        $uploads->forget(self::account(), $video);
        $uploads->ensureUploaded(self::account(), $video);

        self::assertCount(2, $http->requests);
    }

    public function testTheInstancesRefusalReachesTheUser(): void
    {
        $http = new RoutedHttpClient([self::MEDIA => self::refusal('Frame rate is too high')]);

        $this->expectException(SocialPostRefusedException::class);
        $this->expectExceptionMessage('Frame rate is too high');
        $this->uploads($http)->ensureUploaded(self::account(), $this->film('film'));
    }

    public function testAProcessingRefusalReachesTheUserAndTheUploadIsForgotten(): void
    {
        $polls = [self::refusal('Frame rate is too high'), self::uploaded('v1')];
        $http = self::processingInstance($polls);
        $uploads = $this->uploads($http);
        $video = $this->film('film');

        try {
            $uploads->ensureUploaded(self::account(), $video);
            self::fail('The video must be refused.');
        } catch (SocialMediaRefusedException $exception) {
            self::assertSame('Frame rate is too high', $exception->getMessage());
        }
        $uploads->ensureUploaded(self::account(), $video);

        self::assertSame([self::MEDIA, self::POLL, self::MEDIA, self::POLL], $http->requestLines());
    }

    public function testAMediaIdTheInstanceNoLongerKnowsIsForgotten(): void
    {
        $gone = new MockResponse('{"error":"Record not found"}', ['http_code' => Response::HTTP_NOT_FOUND]);
        $polls = [$gone, self::uploaded('v1')];
        $http = self::processingInstance($polls);
        $uploads = $this->uploads($http);
        $video = $this->film('film');

        try {
            $uploads->ensureUploaded(self::account(), $video);
            self::fail('The video is gone.');
        } catch (SocialNetworkUnreachableException $exception) {
            self::assertSame(
                'Mastodon no longer has the uploaded video. Send again to upload it anew.',
                $exception->getMessage(),
            );
        }
        $uploads->ensureUploaded(self::account(), $video);

        self::assertSame([self::MEDIA, self::POLL, self::MEDIA, self::POLL], $http->requestLines());
    }

    public function testAVideoStillProcessingIsKeptForTheNextSend(): void
    {
        $polls = [...array_fill(0, 31, self::partial()), self::uploaded('v1')];
        $http = self::processingInstance($polls);
        $uploads = $this->uploads($http);
        $video = $this->film('film');

        try {
            $uploads->ensureUploaded(self::account(), $video);
            self::fail('The video must still be processing.');
        } catch (MediaStillProcessingException $exception) {
            self::assertSame('Mastodon is still processing the video. Try again shortly.', $exception->getMessage());
        }

        self::assertSame('v1', $uploads->ensureUploaded(self::account(), $video));
        self::assertCount(1, array_keys($http->requestLines(), self::MEDIA, true));
    }

    public function testAnAnswerWithoutAnIdIsAnUnreachableNetwork(): void
    {
        $http = new RoutedHttpClient([self::MEDIA => new MockResponse('{}')]);

        $this->expectException(SocialNetworkUnreachableException::class);
        $this->expectExceptionMessage('Mastodon gave no id for an uploaded video.');
        $this->uploads($http)->ensureUploaded(self::account(), $this->film('film'));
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
    public function testAFailedUploadSaysNothingWasSent(MockResponse $answer): void
    {
        $uploads = $this->uploads(new RoutedHttpClient([self::MEDIA => $answer]));

        try {
            $uploads->ensureUploaded(self::account(), $this->film('film'));
            self::fail('The upload must fail.');
        } catch (SocialNetworkUnreachableException $exception) {
            self::assertSame(SocialNetworkUnavailableException::class, $exception::class);
        }
    }

    public function testAVanishedFileIsNoRefusalOfTheVideo(): void
    {
        $http = new RoutedHttpClient([]);
        $video = $this->film('film');
        unlink($video->video->path);

        try {
            $this->uploads($http)->ensureUploaded(self::account(), $video);
            self::fail('There is nothing to upload.');
        } catch (StagedMediaNotFoundException $exception) {
            self::assertSame('The staged video can no longer be read. Add it again.', $exception->getMessage());
        }

        self::assertSame([], $http->requests);
    }

    public function testADirectoryInPlaceOfTheFileIsNoRefusalEither(): void
    {
        $video = new StagedVideoModel('clip', 1, 'video/mp4', __DIR__, 4, $this->stagedVideo('film')->facts);

        $this->expectException(StagedMediaNotFoundException::class);
        $this->uploads(new RoutedHttpClient([]))
            ->ensureUploaded(self::account(), new VideoAttachmentModel($video, ''));
    }

    private function film(string $bytes, string $altText = ''): VideoAttachmentModel
    {
        return new VideoAttachmentModel($this->stagedVideo($bytes), $altText);
    }

    private function uploads(RoutedHttpClient $http): MastodonVideoUploads
    {
        return $this->uploadsOver($http->client());
    }

    private function uploadsOver(MockHttpClient $client): MastodonVideoUploads
    {
        return SocialApiWiring::mastodonVideoUploads($client, $this->clock, new ArrayAdapter());
    }

    private static function account(): SocialAccount
    {
        return SocialApiWiring::mastodonAccount();
    }

    /**
     * @param list<MockResponse> $polls answered in turn; every upload is accepted for processing
     */
    private static function processingInstance(array $polls): RoutedHttpClient
    {
        return RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$polls): MockResponse {
                return str_ends_with($url, '/api/v2/media')
                    ? new MockResponse('{"id":"v1","url":null}', ['http_code' => Response::HTTP_ACCEPTED])
                    : (array_shift($polls) ?? self::fail('Too many polls.'));
            },
        );
    }

    private static function uploaded(string $id): MockResponse
    {
        return new MockResponse(json_encode(['id' => $id], \JSON_THROW_ON_ERROR));
    }

    private static function partial(): MockResponse
    {
        return new MockResponse('{"id":"v1","url":null}', ['http_code' => Response::HTTP_PARTIAL_CONTENT]);
    }

    private static function refusal(string $reason): MockResponse
    {
        return new MockResponse(
            json_encode(['error' => $reason], \JSON_THROW_ON_ERROR),
            ['http_code' => Response::HTTP_UNPROCESSABLE_ENTITY],
        );
    }
}
