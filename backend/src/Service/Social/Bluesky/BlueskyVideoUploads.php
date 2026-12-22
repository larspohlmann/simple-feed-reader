<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky;

use App\Entity\SocialAccount;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Fetch\Model\ApiResponseModel;
use App\Service\Social\Bluesky\Exception\BlueskyVideoLimitReachedException;
use App\Service\Social\Bluesky\Exception\BlueskyVideoRefusedException;
use App\Service\Social\Bluesky\Pass\VideoSource\FileVideoSource;
use App\Service\Social\Bluesky\Pass\VideoSource\GifSource;
use App\Service\Social\Bluesky\Pass\VideoSource\VideoSourceInterface;
use App\Service\Social\Bluesky\Support\BlueskyBlob;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\MediaProcessingWait;
use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Publishing\Model\VideoAttachmentModel;
use App\Service\Social\Social\Exception\SocialNetworkUnavailableException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Exception\IOException;

/** Uploads a video or an animated GIF to Bluesky's video service, which turns it into the blob a post embeds. */
final readonly class BlueskyVideoUploads
{
    private const string VIDEO_XRPC = 'https://video.bsky.app/xrpc/app.bsky.video.';
    private const string SERVICE_AUTH = '/xrpc/com.atproto.server.getServiceAuth';
    private const string UPLOAD_BLOB_METHOD = 'com.atproto.repo.uploadBlob';
    private const int SERVICE_TOKEN_SECONDS = 1800;
    private const int KEEP_SECONDS = 1800;
    private const float PART_TRANSFER_SECONDS = 60.0;
    private const int UNNAMED_PART_BYTES = 10_000_000;
    private const string JOB_FAILED = 'JOB_STATE_FAILED';
    private const array LIMIT_ERRORS = ['DailyLimitExceeded', 'TooManyOpenUploads'];
    private const array REFUSAL_ERRORS = [
        'UploadForbidden',
        'VideoTooLarge',
        'UnsupportedContentType',
        'BadAspectRatio',
        'VideoTooLong',
        'UploadFailed',
    ];

    public function __construct(
        private BlueskySessions $sessions,
        private BlueskyApiClient $bluesky,
        private MediaUploadMemory $uploads,
        private ClockInterface $clock,
        private MediaProcessingWait $wait,
    ) {
    }

    /**
     * @return array<mixed> the blob to embed
     *
     * @throws BlueskyVideoLimitReachedException
     * @throws BlueskyVideoRefusedException
     * @throws MediaStillProcessingException when the job is not done after 30 seconds; a retry resumes it
     */
    public function uploadGif(SocialAccount $account, MediaAttachmentModel $gif): array
    {
        return $this->upload($account, new GifSource($gif));
    }

    /**
     * @return array<mixed> the blob to embed
     *
     * @throws BlueskyVideoLimitReachedException
     * @throws BlueskyVideoRefusedException
     * @throws MediaStillProcessingException when the job is not done after 30 seconds; a retry resumes it
     * @throws StagedMediaNotFoundException when the staged file is gone
     * @throws IOException when the staged file is there but cannot be read
     */
    public function uploadVideo(SocialAccount $account, VideoAttachmentModel $video): array
    {
        return $this->upload($account, new FileVideoSource($video->video));
    }

    /** @return array<mixed> */
    private function upload(SocialAccount $account, VideoSourceInterface $source): array
    {
        return $this->uploads->ensureUploaded(
            $account,
            $source->uploadKey(),
            fn (): array => $this->awaitBlob($account, $source),
            self::KEEP_SECONDS,
        );
    }

    /** @return array<string, mixed> */
    private function awaitBlob(SocialAccount $account, VideoSourceInterface $source): array
    {
        $token = $this->fetchServiceToken($account);
        $jobKey = $source->uploadKey() . "\nvideo-job";
        $job = $this->uploads->ensureUploaded(
            $account,
            $jobKey,
            fn (): array => ['jobId' => SocialNetworkUnavailableException::whileUploading(
                fn (): string => $this->sendInParts($token, $source),
            )],
            self::KEEP_SECONDS,
        );

        try {
            return $this->pollBlob($token, self::requireJobId($job['jobId'] ?? null), $source);
        } catch (BlueskyVideoRefusedException $exception) {
            $this->uploads->forget($account, $jobKey);

            throw $exception;
        }
    }

    private function fetchServiceToken(SocialAccount $account): string
    {
        $query = sprintf(
            '?aud=did:web:%s&lxm=%s&exp=%d',
            parse_url($account->getServiceUrl(), PHP_URL_HOST),
            self::UPLOAD_BLOB_METHOD,
            $this->clock->now()->getTimestamp() + self::SERVICE_TOKEN_SECONDS,
        );
        $answer = BlueskySessions::accepted($this->sessions->askAs($account, self::SERVICE_AUTH . $query));

        return JsonNodeModel::fromValue($answer->json())->string('token')
            ?? throw new SocialNetworkUnreachableException('Bluesky gave no token for its video service.');
    }

    private function sendInParts(string $token, VideoSourceInterface $source): string
    {
        $sizeBytes = $source->sizeBytes();
        $start = $this->askVideoService($token, ApiRequestModel::postJson(self::VIDEO_XRPC . 'startUpload', [
            'sizeBytes' => $sizeBytes,
            'mimeType' => $source->mimeType(),
            'name' => $source->name(),
            ...($source->dimensions() ?? []),
        ]));
        $job = self::requireAccepted($start);
        $jobId = self::requireJobId($job->string('jobId'));
        $partSize = self::computePartSize($job, $sizeBytes);
        $partCount = (int) ceil($sizeBytes / $partSize);
        for ($part = 1; $part <= $partCount; ++$part) {
            $url = sprintf('%suploadPart?jobId=%s&partNumber=%d', self::VIDEO_XRPC, rawurlencode($jobId), $part);
            self::requireAccepted($this->askVideoService($token, ApiRequestModel::postBytes(
                $url,
                $source->readPart(($part - 1) * $partSize, $partSize),
                'application/octet-stream',
            )->transferringUpTo(self::PART_TRANSFER_SECONDS)));
        }

        return $this->finishUpload($token, $jobId);
    }

    /** Bluesky's part size where it names one; otherwise the file split by its part count, or into bounded parts. */
    private static function computePartSize(JsonNodeModel $job, int $sizeBytes): int
    {
        $splitInto = max(1, $job->int('partCount') ?? (int) ceil($sizeBytes / self::UNNAMED_PART_BYTES));

        return max(1, $job->int('partSizeBytes') ?? (int) ceil($sizeBytes / $splitInto));
    }

    private function finishUpload(string $token, string $jobId): string
    {
        $answer = $this->askVideoService(
            $token,
            ApiRequestModel::postJson(self::VIDEO_XRPC . 'finishUpload', ['jobId' => $jobId]),
        );

        return self::requireAccepted($answer)->string('completedJobId') ?? $jobId;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws BlueskyVideoRefusedException
     * @throws MediaStillProcessingException
     */
    private function pollBlob(string $token, string $jobId, VideoSourceInterface $source): array
    {
        $url = self::VIDEO_XRPC . 'getJobStatus?jobId=' . rawurlencode($jobId);

        return $this->wait->awaitResult(
            fn (): ?array => $this->findFinishedBlob($token, $url, $source),
            'Bluesky is still processing the video. Try again shortly.',
        );
    }

    /**
     * @return array<string, mixed>|null null while the job is still running
     *
     * @throws BlueskyVideoRefusedException
     */
    private function findFinishedBlob(string $token, string $url, VideoSourceInterface $source): ?array
    {
        $answer = $this->askVideoService($token, ApiRequestModel::get($url));
        $jobStatus = self::requireAccepted($answer)->node('jobStatus');
        $rawStatus = $answer->json()['jobStatus'] ?? null;
        $blob = BlueskyBlob::parse(\is_array($rawStatus) ? ($rawStatus['blob'] ?? null) : null);
        if (null !== $blob) {
            return $blob;
        }
        if (self::JOB_FAILED === $jobStatus->string('state') || null !== $jobStatus->string('error')) {
            throw new BlueskyVideoRefusedException(
                $jobStatus->string('message') ?? self::describeFailedJob($source),
            );
        }

        return null;
    }

    private static function describeFailedJob(VideoSourceInterface $source): string
    {
        return 'image/gif' === $source->mimeType()
            ? 'Bluesky could not make a video of this GIF.'
            : 'Bluesky could not process this video.';
    }

    private function askVideoService(string $token, ApiRequestModel $request): ApiResponseModel
    {
        return $this->bluesky->answer($request->withHeaders(['Authorization' => 'Bearer ' . $token]));
    }

    private static function requireJobId(mixed $jobId): string
    {
        return \is_string($jobId)
            ? $jobId
            : throw new SocialNetworkUnreachableException('Bluesky started no video job.');
    }

    private static function requireAccepted(ApiResponseModel $answer): JsonNodeModel
    {
        $body = JsonNodeModel::fromValue($answer->json());
        $error = $body->string('error');
        if (\in_array($error, self::LIMIT_ERRORS, true)) {
            throw new BlueskyVideoLimitReachedException(
                $body->string('message') ?? 'Bluesky takes no more video uploads from this account right now.',
            );
        }
        if (\in_array($error, self::REFUSAL_ERRORS, true)) {
            throw new BlueskyVideoRefusedException($body->string('message') ?? 'Bluesky refused this video.');
        }
        BlueskyApiClient::accepted($answer);

        return $body;
    }
}
