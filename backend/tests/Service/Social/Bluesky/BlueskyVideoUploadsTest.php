<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky;

use App\Entity\SocialAccount;
use App\Service\Social\Bluesky\BlueskyVideoUploads;
use App\Service\Social\Bluesky\Exception\BlueskyVideoLimitReachedException;
use App\Service\Social\Bluesky\Exception\BlueskyVideoRefusedException;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\SocialApiWiring;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class BlueskyVideoUploadsTest extends TestCase
{
    use AssignsEntityIds;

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

    public function testAStillProcessingJobIsGivenUpAfterThirtySecondsWithoutAFinalSleep(): void
    {
        $http = $this->videoService([]);

        try {
            $this->uploads($http)->uploadGif(self::account(), self::gif('GIF89a0123456789'));
            self::fail('The job must still be processing.');
        } catch (MediaStillProcessingException) {
            self::assertSame(31, $this->countRequests($http, self::STATUS));
            self::assertSame(1_797_768_030, $this->clock->now()->getTimestamp());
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
