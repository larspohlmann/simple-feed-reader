<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky;

use App\Entity\SocialAccount;
use App\Service\Social\Bluesky\BlueskyVideoUploads;
use App\Service\Social\Bluesky\Exception\BlueskyVideoLimitReachedException;
use App\Service\Social\Bluesky\Exception\BlueskyVideoRefusedException;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Publishing\Model\VideoAttachmentModel;
use App\Service\Social\Social\Exception\SocialNetworkUnavailableException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\SocialApiWiring;
use App\Tests\Support\StagesVideoFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class BlueskyVideoUploadsTest extends TestCase
{
    use AssignsEntityIds;
    use StagesVideoFiles;

    private const string SERVICE_AUTH = 'GET https://pds.example.test/xrpc/com.atproto.server.getServiceAuth'
        . '?aud=did:web:pds.example.test&lxm=com.atproto.repo.uploadBlob&exp=1797769800';
    private const string VIDEO = 'https://video.bsky.app/xrpc/app.bsky.video.';
    private const string START = 'POST ' . self::VIDEO . 'startUpload';
    private const string FINISH = 'POST ' . self::VIDEO . 'finishUpload';
    private const string STATUS = 'GET ' . self::VIDEO . 'getJobStatus?jobId=job-1';
    private const array BLOB = ['$type' => 'blob', 'ref' => ['$link' => 'bafkrei-gif'], 'mimeType' => 'video/mp4'];

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-20 12:00:00 UTC');
    }

    public function testAGifGoesThroughTheVideoServiceInParts(): void
    {
        $http = $this->videoService([self::completed()]);

        $blob = $this->uploads($http)->uploadGif(self::account(), self::gif('GIF89a0123456789'));

        self::assertSame(self::BLOB, $blob);
        self::assertSame([
            'POST https://pds.example.test/xrpc/com.atproto.server.createSession',
            self::SERVICE_AUTH,
            self::START,
            'POST ' . self::VIDEO . 'uploadPart?jobId=job-1&partNumber=1',
            'POST ' . self::VIDEO . 'uploadPart?jobId=job-1&partNumber=2',
            self::FINISH,
            self::STATUS,
        ], $http->requestLines());
        $requests = array_slice($http->requests, 2);
        self::assertContains('Authorization: Bearer service-token', $requests[0]['headers']);
        self::assertContains('Authorization: Bearer service-token', $requests[4]['headers']);
        self::assertSame([
            'sizeBytes' => 16,
            'mimeType' => 'image/gif',
            'name' => 'gif.gif',
            'width' => 4,
            'height' => 3,
        ], json_decode($requests[0]['body'], true));
        self::assertSame(['GIF89a0123', '456789'], [$requests[1]['body'], $requests[2]['body']]);
        self::assertContains('Content-Type: application/octet-stream', $requests[1]['headers']);
        self::assertSame(['jobId' => 'job-1'], json_decode($requests[3]['body'], true));
    }

    public function testTheJobIsPolledUntilItHasABlob(): void
    {
        $http = $this->videoService([self::processing(), self::processing(), self::completed()]);

        $blob = $this->uploads($http)->uploadGif(self::account(), self::gif('GIF89a0123456789'));

        self::assertSame(self::BLOB, $blob);
        self::assertSame(3, $this->countRequests($http, self::STATUS));
        self::assertSame(1_797_768_002, $this->clock->now()->getTimestamp());
    }

    public function testAlreadyExistsStillYieldsTheBlob(): void
    {
        $existing = self::json(['jobStatus' => [
            'jobId' => 'job-1',
            'state' => 'JOB_STATE_FAILED',
            'error' => 'already_exists',
            'message' => 'Video already exists',
            'blob' => self::BLOB,
        ]]);
        $http = $this->videoService([$existing]);

        $blob = $this->uploads($http)->uploadGif(self::account(), self::gif('GIF89a0123456789'));

        self::assertSame(self::BLOB, $blob);
        self::assertSame(1, $this->countRequests($http, self::STATUS));
    }

    public function testADifferentCompletedJobIsPolledInstead(): void
    {
        $http = RoutedHttpClient::answering(static fn (string $method, string $url): MockResponse => match (true) {
            str_ends_with($url, 'createSession') => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            str_contains($url, 'getServiceAuth') => self::json(['token' => 'service-token']),
            str_ends_with($url, 'startUpload') => self::json(
                ['jobId' => 'job-1', 'partSizeBytes' => 100, 'partCount' => 1],
            ),
            str_contains($url, 'uploadPart') => self::json([]),
            str_ends_with($url, 'finishUpload') => self::json(['completedJobId' => 'job-0']),
            str_ends_with($url, 'getJobStatus?jobId=job-0') => self::completed(),
            default => self::fail('Unrouted request: ' . $method . ' ' . $url),
        });

        self::assertSame(self::BLOB, $this->uploads($http)->uploadGif(self::account(), self::gif('GIF89a')));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusalsNoRetryCanFix(): iterable
    {
        yield 'start: aspect ratio' => ['startUpload', 'BadAspectRatio'];
        yield 'start: too long' => ['startUpload', 'VideoTooLong'];
        yield 'finish: upload failed' => ['finishUpload', 'UploadFailed'];
    }

    #[DataProvider('refusalsNoRetryCanFix')]
    public function testARefusalNoRetryCanFixCarriesBlueskysMessage(string $step, string $error): void
    {
        $refusal = new MockResponse(
            json_encode(['error' => $error, 'message' => 'Bluesky says no'], \JSON_THROW_ON_ERROR),
            ['http_code' => Response::HTTP_BAD_REQUEST],
        );
        $http = 'startUpload' === $step ? $this->videoService([], $refusal) : $this->videoService([], null, $refusal);

        try {
            $this->uploads($http)->uploadGif(self::account(), self::gif('GIF89a0123456789'));
            self::fail('The upload must be refused.');
        } catch (BlueskyVideoRefusedException $exception) {
            self::assertSame('Bluesky says no', $exception->getMessage());
        }
    }

    public function testTheDailyLimitIsItsOwnProblem(): void
    {
        $http = $this->videoService([], new MockResponse(
            json_encode(['error' => 'DailyLimitExceeded', 'message' => 'Too many'], \JSON_THROW_ON_ERROR),
            ['http_code' => Response::HTTP_TOO_MANY_REQUESTS],
        ));

        $this->expectException(BlueskyVideoLimitReachedException::class);
        $this->uploads($http)->uploadGif(self::account(), self::gif('GIF89a0123456789'));
    }

    public function testUploadForbiddenCarriesBlueskysMessage(): void
    {
        $http = $this->videoService([], new MockResponse(
            json_encode(
                ['error' => 'UploadForbidden', 'message' => 'Verify your email to upload videos.'],
                \JSON_THROW_ON_ERROR,
            ),
            ['http_code' => Response::HTTP_FORBIDDEN],
        ));

        try {
            $this->uploads($http)->uploadGif(self::account(), self::gif('GIF89a0123456789'));
            self::fail('The upload must be refused.');
        } catch (BlueskyVideoRefusedException $exception) {
            self::assertSame('Verify your email to upload videos.', $exception->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function failedJobs(): iterable
    {
        yield 'error and state' => [
            ['state' => 'JOB_STATE_FAILED', 'error' => 'VideoTooLong', 'message' => 'Too long'],
            'Too long',
        ];
        yield 'state only' => [['state' => 'JOB_STATE_FAILED'], 'Bluesky could not make a video of this GIF.'];
        yield 'error only' => [['error' => 'VideoTooLong'], 'Bluesky could not make a video of this GIF.'];
    }

    /** @param array<string, string> $status */
    #[DataProvider('failedJobs')]
    public function testAFailedJobIsRefused(array $status, string $message): void
    {
        $failed = self::json(['jobStatus' => ['jobId' => 'job-1', ...$status]]);

        $this->expectException(BlueskyVideoRefusedException::class);
        $this->expectExceptionMessage($message);
        $this->uploads($this->videoService([$failed]))->uploadGif(self::account(), self::gif('GIF89a0123456789'));
    }

    public function testARefusedJobIsForgottenSoARetryStartsFresh(): void
    {
        $failed = self::json(['jobStatus' => ['jobId' => 'job-1', 'state' => 'JOB_STATE_FAILED']]);
        $http = $this->videoService([$failed, self::completed()]);
        $uploads = $this->uploads($http);
        $gif = self::gif('GIF89a0123456789');

        try {
            $uploads->uploadGif(self::account(), $gif);
            self::fail('The job must be refused.');
        } catch (BlueskyVideoRefusedException) {
            self::assertSame(1, $this->countRequests($http, self::START));
        }

        self::assertSame(self::BLOB, $uploads->uploadGif(self::account(), $gif));
        self::assertSame(2, $this->countRequests($http, self::START));
        self::assertSame(2, $this->countRequests($http, self::STATUS));
    }

    public function testAJobWithoutPartSizesIsSentInOnePart(): void
    {
        $http = $this->videoService([self::completed()], self::json(['jobId' => 'job-1']));

        $this->uploads($http)->uploadGif(self::account(), self::gif('GIF89a0123456789'));

        $parts = array_values(array_filter(
            $http->requests,
            static fn (array $request): bool => str_contains($request['url'], 'uploadPart'),
        ));
        self::assertCount(1, $parts);
        self::assertSame('GIF89a0123456789', $parts[0]['body']);
    }

    public function testAZeroPartSizeStillMakesProgress(): void
    {
        $http = $this->videoService(
            [self::completed()],
            self::json(['jobId' => 'job-1', 'partSizeBytes' => 0, 'partCount' => 2]),
        );

        $this->uploads($http)->uploadGif(self::account(), self::gif('GI'));

        $parts = array_values(array_filter(
            $http->requests,
            static fn (array $request): bool => str_contains($request['url'], 'uploadPart'),
        ));
        self::assertSame(['G', 'I'], array_column($parts, 'body'));
    }

    public function testAFinishWithoutACompletedJobPollsTheStartedJob(): void
    {
        $http = $this->videoService([self::completed()], null, self::json([]));

        self::assertSame(
            self::BLOB,
            $this->uploads($http)->uploadGif(self::account(), self::gif('GIF89a0123456789')),
        );
        self::assertSame(1, $this->countRequests($http, self::STATUS));
    }

    public function testAStillProcessingJobIsGivenUpAfterThirtyOneStatusRequests(): void
    {
        $http = $this->videoService([]);

        try {
            $this->uploads($http)->uploadGif(self::account(), self::gif('GIF89a0123456789'));
            self::fail('The job must still be processing.');
        } catch (MediaStillProcessingException) {
            self::assertSame(31, $this->countRequests($http, self::STATUS));
        }
    }

    public function testARetryResumesTheJob(): void
    {
        $http = $this->videoService([...array_fill(0, 31, self::processing()), self::completed()]);
        $uploads = $this->uploads($http);
        $gif = self::gif('GIF89a0123456789');

        try {
            $uploads->uploadGif(self::account(), $gif);
            self::fail('The job must still be processing.');
        } catch (MediaStillProcessingException) {
            self::assertSame(31, $this->countRequests($http, self::STATUS));
        }

        $blob = $uploads->uploadGif(self::account(), $gif);

        self::assertSame(self::BLOB, $blob);
        self::assertSame(1, $this->countRequests($http, self::START));
        self::assertSame(32, $this->countRequests($http, self::STATUS));
        self::assertSame(1, $this->countRequests($http, self::FINISH));
        $uploads->uploadGif(self::account(), $gif);
        self::assertSame(32, $this->countRequests($http, self::STATUS));
    }

    public function testAVideoIsReadPartByPartFromItsFile(): void
    {
        $bytes = self::filmBytes(25_000_000);
        $http = $this->videoService(
            [self::completed()],
            self::json(['jobId' => 'job-1', 'partSizeBytes' => 10_000_000, 'partCount' => 3]),
        );

        $blob = $this->uploads($http)->uploadVideo(self::account(), $this->film($bytes));

        self::assertSame(self::BLOB, $blob);
        self::assertSame([
            'sizeBytes' => 25_000_000,
            'mimeType' => 'video/mp4',
            'name' => 'clip.mp4',
            'width' => 640,
            'height' => 360,
        ], self::startSent($http));
        $parts = self::partsSent($http);
        self::assertSame([10_000_000, 10_000_000, 5_000_000], array_map(\strlen(...), $parts));
        self::assertSame(hash('sha256', $bytes), hash('sha256', implode('', $parts)));
    }

    /** @return iterable<string, array{array<string, mixed>, list<int>}> */
    public static function jobsWithoutAPartSize(): iterable
    {
        yield 'nothing named' => [['jobId' => 'job-1'], [8_333_334, 8_333_334, 8_333_332]];
        yield 'only a count' => [['jobId' => 'job-1', 'partCount' => 4], [6_250_000, 6_250_000, 6_250_000, 6_250_000]];
    }

    /**
     * @param array<string, mixed> $job
     * @param list<int>            $sizes
     */
    #[DataProvider('jobsWithoutAPartSize')]
    public function testAVideoWithoutANamedPartSizeIsSentInBoundedParts(array $job, array $sizes): void
    {
        $bytes = self::filmBytes(25_000_000);
        $http = $this->videoService([self::completed()], self::json($job));

        $this->uploads($http)->uploadVideo(self::account(), $this->film($bytes));

        $parts = self::partsSent($http);
        self::assertSame($sizes, array_map(\strlen(...), $parts));
        self::assertSame(hash('sha256', $bytes), hash('sha256', implode('', $parts)));
    }

    public function testAVideoWhosePartFailedStartsOver(): void
    {
        $sentParts = 0;
        $http = RoutedHttpClient::answering(
            static function (string $method, string $url) use (&$sentParts): MockResponse {
                return match (true) {
                    str_ends_with($url, 'createSession') => SocialApiWiring::blueskySessionAnswer('jwt-1'),
                    str_contains($url, 'getServiceAuth') => self::json(['token' => 'service-token']),
                    str_ends_with($url, 'startUpload') => self::json(
                        ['jobId' => 'job-1', 'partSizeBytes' => 4, 'partCount' => 2],
                    ),
                    str_contains($url, 'uploadPart') => 2 === ++$sentParts
                        ? new MockResponse('{}', ['http_code' => Response::HTTP_BAD_GATEWAY])
                        : self::json([]),
                    str_ends_with($url, 'finishUpload') => self::json(['completedJobId' => 'job-1']),
                    str_contains($url, 'getJobStatus') => self::completed(),
                    default => self::fail('Unrouted request: ' . $method . ' ' . $url),
                };
            },
        );
        $uploads = $this->uploads($http);
        $film = $this->film('filmfilm');

        try {
            $uploads->uploadVideo(self::account(), $film);
            self::fail('The second part must fail.');
        } catch (SocialNetworkUnavailableException) {
            self::assertSame(1, $this->countRequests($http, self::START));
        }

        self::assertSame(self::BLOB, $uploads->uploadVideo(self::account(), $film));
        self::assertSame(2, $this->countRequests($http, self::START));
        self::assertSame(['film', 'film', 'film', 'film'], self::partsSent($http));
    }

    /** @return iterable<string, array{string, string}> */
    public static function uploadStepsThatMayGoUnanswered(): iterable
    {
        foreach (['startUpload', 'uploadPart', 'finishUpload'] as $step) {
            yield $step . ': 502' => [$step, '502'];
            yield $step . ': timeout' => [$step, 'timeout'];
        }
    }

    #[DataProvider('uploadStepsThatMayGoUnanswered')]
    public function testAFailedUploadStepSaysNothingWasSent(string $failingStep, string $failure): void
    {
        $uploads = $this->uploads($this->videoServiceFailingAt($failingStep, $failure));

        $sends = [
            fn (): array => $uploads->uploadVideo(self::account(), $this->film('film')),
            static fn (): array => $uploads->uploadGif(self::account(), self::gif('GIF89a')),
        ];
        foreach ($sends as $upload) {
            try {
                $upload();
                self::fail('The upload must fail.');
            } catch (SocialNetworkUnreachableException $exception) {
                self::assertSame(SocialNetworkUnavailableException::class, $exception::class);
            }
        }
    }

    public function testAChangedDescriptionDoesNotUploadTheVideoAgain(): void
    {
        $http = $this->videoService([self::completed()]);
        $uploads = $this->uploads($http);
        $video = $this->stagedVideo('film');

        $uploads->uploadVideo(self::account(), new VideoAttachmentModel($video, 'A film'));
        $blob = $uploads->uploadVideo(self::account(), new VideoAttachmentModel($video, 'A better word'));

        self::assertSame(self::BLOB, $blob);
        self::assertSame(1, $this->countRequests($http, self::START));
    }

    public function testEveryByteIsSentWhateverPartCountBlueskyNames(): void
    {
        $http = $this->videoService(
            [self::completed()],
            self::json(['jobId' => 'job-1', 'partSizeBytes' => 4, 'partCount' => 1]),
        );

        $this->uploads($http)->uploadVideo(self::account(), $this->film('filmfilm!'));

        self::assertSame(['film', 'film', '!'], self::partsSent($http));
    }

    public function testAVideoOfUnknownSizeStatesNone(): void
    {
        $http = $this->videoService([self::completed()]);
        $film = new VideoAttachmentModel($this->stagedVideo('film', new VideoFactsModel(640, null, null)), '');

        $this->uploads($http)->uploadVideo(self::account(), $film);

        self::assertSame(['sizeBytes' => 4, 'mimeType' => 'video/mp4', 'name' => 'clip.mp4'], self::startSent($http));
    }

    /** @return iterable<string, array{string, string}> */
    public static function typesAndNames(): iterable
    {
        yield 'QuickTime' => ['video/quicktime', 'clip.mov'];
        yield 'WebM' => ['video/webm', 'clip.webm'];
    }

    #[DataProvider('typesAndNames')]
    public function testAVideoIsNamedAfterItsType(string $mimeType, string $name): void
    {
        $http = $this->videoService([self::completed()]);
        $staged = $this->stagedVideo('film');
        $typed = new StagedVideoModel('clip', 1, $mimeType, $staged->path, 4, $staged->facts);

        $this->uploads($http)->uploadVideo(self::account(), new VideoAttachmentModel($typed, ''));

        self::assertSame($name, self::startSent($http)['name']);
    }

    public function testAShortPartOfAStagedFileIsOurOwnFailure(): void
    {
        $http = $this->videoService([self::completed()]);
        $staged = $this->stagedVideo('film');
        $short = new StagedVideoModel('clip', 1, 'video/mp4', $staged->path, 8, $staged->facts);

        $this->expectException(IOException::class);

        try {
            $this->uploads($http)->uploadVideo(self::account(), new VideoAttachmentModel($short, ''));
        } finally {
            self::assertSame(0, $this->countRequests($http, self::FINISH));
        }
    }

    public function testAVanishedFileAsksForTheVideoAgain(): void
    {
        $http = $this->videoService([self::completed()]);
        $video = $this->film('film');
        unlink($video->video->path);

        try {
            $this->uploads($http)->uploadVideo(self::account(), $video);
            self::fail('There is nothing to upload.');
        } catch (StagedMediaNotFoundException $exception) {
            self::assertSame('The staged video can no longer be read. Add it again.', $exception->getMessage());
        }

        self::assertSame(0, $this->countRequests($http, self::FINISH));
    }

    public function testAFailedVideoJobDoesNotSpeakOfAGif(): void
    {
        $failed = self::json(['jobStatus' => ['jobId' => 'job-1', 'state' => 'JOB_STATE_FAILED']]);

        $this->expectException(BlueskyVideoRefusedException::class);
        $this->expectExceptionMessage('Bluesky could not process this video.');

        $this->uploads($this->videoService([$failed]))->uploadVideo(self::account(), $this->film('film'));
    }

    public function testAStillProcessingUploadSpeaksOfAVideo(): void
    {
        $this->expectException(MediaStillProcessingException::class);
        $this->expectExceptionMessage('Bluesky is still processing the video. Try again shortly.');

        $this->uploads($this->videoService([]))->uploadVideo(self::account(), $this->film('film'));
    }

    public function testAPartMayTakeAMinuteToArrive(): void
    {
        $part = self::json([]);
        $http = RoutedHttpClient::answering(static fn (string $method, string $url): MockResponse => match (true) {
            str_ends_with($url, 'createSession') => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            str_contains($url, 'getServiceAuth') => self::json(['token' => 'service-token']),
            str_ends_with($url, 'startUpload') => self::json(['jobId' => 'job-1']),
            str_contains($url, 'uploadPart') => $part,
            str_ends_with($url, 'finishUpload') => self::json([]),
            str_contains($url, 'getJobStatus') => self::completed(),
            default => self::fail('Unrouted request: ' . $method . ' ' . $url),
        });

        $this->uploads($http)->uploadVideo(self::account(), $this->film('film'));

        $options = $part->getRequestOptions();
        self::assertSame([60.0, 60.0], [$options['timeout'], $options['max_duration']]);
    }

    /**
     * @param list<MockResponse> $statuses answered in turn to getJobStatus
     * @param MockResponse|null $start answer to startUpload; a two-part job when null
     * @param MockResponse|null $finish answer to finishUpload
     */
    private function videoService(
        array $statuses,
        ?MockResponse $start = null,
        ?MockResponse $finish = null,
    ): RoutedHttpClient {
        $polled = 0;

        return RoutedHttpClient::answering(
            function (string $method, string $url) use ($statuses, $start, $finish, &$polled): MockResponse {
                $line = $method . ' ' . $url;

                return match (true) {
                    str_ends_with($line, 'createSession') => SocialApiWiring::blueskySessionAnswer('jwt-1'),
                    str_contains($line, 'getServiceAuth') => self::json(['token' => 'service-token']),
                    self::START === $line => $start ?? self::json(
                        ['jobId' => 'job-1', 'partSizeBytes' => 10, 'partCount' => 2],
                    ),
                    str_contains($line, 'uploadPart') => self::json([]),
                    self::FINISH === $line => $finish ?? self::json(['completedJobId' => 'job-1']),
                    self::STATUS === $line => $statuses[$polled++] ?? self::processing(),
                    default => self::fail('Unrouted request: ' . $line),
                };
            },
        );
    }

    private function videoServiceFailingAt(string $failingStep, string $failure): RoutedHttpClient
    {
        return RoutedHttpClient::answering(
            static function (string $method, string $url) use ($failingStep, $failure): MockResponse {
                return match (true) {
                    str_ends_with($url, 'createSession') => SocialApiWiring::blueskySessionAnswer('jwt-1'),
                    str_contains($url, 'getServiceAuth') => self::json(['token' => 'service-token']),
                    str_contains($url, $failingStep) => self::failedAnswer($failure),
                    str_ends_with($url, 'startUpload') => self::json(['jobId' => 'job-1']),
                    str_contains($url, 'uploadPart') => self::json([]),
                    default => self::fail('Unrouted request: ' . $method . ' ' . $url),
                };
            },
        );
    }

    private static function failedAnswer(string $failure): MockResponse
    {
        return 'timeout' === $failure
            ? new MockResponse((static function (): \Generator {
                yield '';
            })())
            : new MockResponse('{}', ['http_code' => Response::HTTP_BAD_GATEWAY]);
    }

    private function uploads(RoutedHttpClient $http): BlueskyVideoUploads
    {
        return SocialApiWiring::blueskyVideoUploads($http->client(), $this->clock, new ArrayAdapter());
    }

    private function countRequests(RoutedHttpClient $http, string $line): int
    {
        return \count(array_filter($http->requestLines(), static fn (string $candidate): bool => $candidate === $line));
    }

    private static function completed(): MockResponse
    {
        return self::json([
            'jobStatus' => ['jobId' => 'job-1', 'state' => 'JOB_STATE_COMPLETED', 'blob' => self::BLOB],
        ]);
    }

    private static function processing(): MockResponse
    {
        return self::json(['jobStatus' => ['jobId' => 'job-1', 'state' => 'JOB_STATE_PROCESSING']]);
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body): MockResponse
    {
        return new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function film(string $bytes): VideoAttachmentModel
    {
        return new VideoAttachmentModel($this->stagedVideo($bytes), 'A film');
    }

    /** Bytes that differ from part to part, so a part read at the wrong offset shows. */
    private static function filmBytes(int $length): string
    {
        return substr(str_repeat(implode('', range('a', 'w')), intdiv($length, 23) + 1), 0, $length);
    }

    /** @return array<mixed> */
    private static function startSent(RoutedHttpClient $http): array
    {
        foreach ($http->requests as $request) {
            if (str_ends_with($request['url'], 'startUpload')) {
                $start = json_decode($request['body'], true);
                self::assertIsArray($start);

                return $start;
            }
        }

        self::fail('No upload was started.');
    }

    /** @return list<string> */
    private static function partsSent(RoutedHttpClient $http): array
    {
        return array_column(array_values(array_filter(
            $http->requests,
            static fn (array $request): bool => str_contains($request['url'], 'uploadPart'),
        )), 'body');
    }

    private static function account(): SocialAccount
    {
        return self::withId(SocialApiWiring::blueskyAccount(), 7);
    }

    private static function gif(string $bytes): MediaAttachmentModel
    {
        return new MediaAttachmentModel(new StagedMediaModel(
            'gif',
            1,
            MediaType::Image,
            'image/gif',
            $bytes,
            4,
            3,
            true,
            'data:image/jpeg;base64,',
        ), 'A loop');
    }
}
