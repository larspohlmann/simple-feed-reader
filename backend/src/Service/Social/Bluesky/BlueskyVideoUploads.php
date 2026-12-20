<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky;

use App\Entity\SocialAccount;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Fetch\Model\ApiResponseModel;
use App\Service\Social\Bluesky\Exception\BlueskyVideoLimitReachedException;
use App\Service\Social\Bluesky\Exception\BlueskyVideoRefusedException;
use App\Service\Social\Bluesky\Support\BlueskyBlob;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Media\MediaProcessingWait;
use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use Symfony\Component\Clock\ClockInterface;

/** Uploads an animated GIF to Bluesky's video service, which turns it into the video blob a post embeds. */
final readonly class BlueskyVideoUploads
{
    private const string VIDEO_XRPC = 'https://video.bsky.app/xrpc/app.bsky.video.';
    private const string SERVICE_AUTH = '/xrpc/com.atproto.server.getServiceAuth';
    private const string UPLOAD_BLOB_METHOD = 'com.atproto.repo.uploadBlob';
    private const int SERVICE_TOKEN_SECONDS = 1800;
    private const int KEEP_SECONDS = 1800;
    private const float PART_TIMEOUT_SECONDS = 30.0;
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
        return $this->uploads->ensureUploaded(
            $account,
            $gif->uploadKey(),
            fn (): array => $this->awaitBlob($account, $gif),
            self::KEEP_SECONDS,
        );
    }

    /** @return array<string, mixed> */
    private function awaitBlob(SocialAccount $account, MediaAttachmentModel $gif): array
    {
        $token = $this->fetchServiceToken($account);
        $jobKey = $gif->uploadKey() . "\nvideo-job";
        $job = $this->uploads->ensureUploaded(
            $account,
            $jobKey,
            fn (): array => ['jobId' => $this->sendGifInParts($token, $gif)],
            self::KEEP_SECONDS,
        );

        try {
            return $this->pollBlob($token, self::requireJobId($job['jobId'] ?? null));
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

    private function sendGifInParts(string $token, MediaAttachmentModel $gif): string
    {
        $start = $this->askVideoService($token, ApiRequestModel::postJson(self::VIDEO_XRPC . 'startUpload', [
            'sizeBytes' => \strlen($gif->media->bytes),
            'mimeType' => 'image/gif',
            'name' => $gif->media->id . '.gif',
            'width' => $gif->media->width,
            'height' => $gif->media->height,
        ]));
        $job = self::requireAccepted($start);
        $jobId = self::requireJobId($job->string('jobId'));
        $partSize = max(1, $job->int('partSizeBytes') ?? \strlen($gif->media->bytes));
        $partCount = $job->int('partCount') ?? 1;
        for ($part = 1; $part <= $partCount; ++$part) {
            $bytes = substr($gif->media->bytes, ($part - 1) * $partSize, $partSize);
            $url = sprintf('%suploadPart?jobId=%s&partNumber=%d', self::VIDEO_XRPC, rawurlencode($jobId), $part);
            self::requireAccepted($this->askVideoService($token, ApiRequestModel::postBytes(
                $url,
                $bytes,
                'application/octet-stream',
            )->waitingUpTo(self::PART_TIMEOUT_SECONDS)));
        }

        return $this->finishUpload($token, $jobId);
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
    private function pollBlob(string $token, string $jobId): array
    {
        $url = self::VIDEO_XRPC . 'getJobStatus?jobId=' . rawurlencode($jobId);

        return $this->wait->awaitResult(
            fn (): ?array => $this->findFinishedBlob($token, $url),
            'Bluesky is still processing the animation. Try again shortly.',
        );
    }

    /**
     * @return array<string, mixed>|null null while the job is still running
     *
     * @throws BlueskyVideoRefusedException
     */
    private function findFinishedBlob(string $token, string $url): ?array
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
                $jobStatus->string('message') ?? 'Bluesky could not make a video of this GIF.',
            );
        }

        return null;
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
