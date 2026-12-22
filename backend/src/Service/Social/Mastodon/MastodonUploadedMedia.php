<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Fetch\Model\ApiResponseModel;
use App\Service\Social\Media\MediaProcessingWait;
use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Social\Exception\SocialNetworkUnavailableException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

/** A file on the account's instance: uploaded once, awaited while processed, remembered until a status takes it. */
final readonly class MastodonUploadedMedia
{
    private const string UPLOAD = '/api/v2/media';
    private const string PROCESSED = '/api/v1/media/';
    private const int UNATTACHED_KEEP_SECONDS = 21600;

    public function __construct(
        private MastodonAccountApi $mastodon,
        private MediaUploadMemory $uploads,
        private MediaProcessingWait $wait,
    ) {
    }

    public static function buildUploadRequest(SocialAccount $account, DataPart $file, string $altText): ApiRequestModel
    {
        $fields = ['file' => $file, ...('' === $altText ? [] : ['description' => $altText])];

        return ApiRequestModel::postStreamedForm($account->getServiceUrl() . self::UPLOAD, new FormDataPart($fields));
    }

    /**
     * @param \Closure(): ApiRequestModel $buildRequest called only when the file is not on the instance yet
     *
     * @return string the instance's media id, ready to post
     */
    public function ensureReady(SocialAccount $account, string $uploadKey, \Closure $buildRequest): string
    {
        $reference = $this->uploads->ensureUploaded(
            $account,
            $uploadKey,
            fn (): array => $this->upload($account, $buildRequest()),
            self::UNATTACHED_KEEP_SECONDS,
        );
        $id = self::requireId($reference['id'] ?? null);
        if (true === ($reference['processing'] ?? false)) {
            $this->awaitProcessed($account, $uploadKey, $id);
        }

        return $id;
    }

    public function forget(SocialAccount $account, string $uploadKey): void
    {
        $this->uploads->forget($account, $uploadKey);
    }

    /** @return array{id: string, processing: bool} */
    private function upload(SocialAccount $account, ApiRequestModel $request): array
    {
        $answer = SocialNetworkUnavailableException::whileUploading(
            fn (): ApiResponseModel
                => $this->mastodon->writeAs($account, $request, MastodonAccountApi::MEDIA_SCOPE),
        );

        return [
            'id' => self::requireId(JsonNodeModel::fromValue($answer->json())->string('id')),
            'processing' => Response::HTTP_ACCEPTED === $answer->status,
        ];
    }

    /** Mastodon serves a media only until a status holds it, so a processed one is never asked about again. */
    private function awaitProcessed(SocialAccount $account, string $uploadKey, string $id): void
    {
        $outcome = $this->wait->awaitResult(
            fn (): true|SocialMediaRefusedException|SocialNetworkUnreachableException|null
                => $this->findOutcome($account, $id),
            'Mastodon is still processing the video. Try again shortly.',
        );
        if (true !== $outcome) {
            $this->forget($account, $uploadKey);

            throw $outcome;
        }
        $this->uploads->remember(
            $account,
            $uploadKey,
            ['id' => $id, 'processing' => false],
            self::UNATTACHED_KEEP_SECONDS,
        );
    }

    /** A failure that ends the upload is returned, so it is forgotten before it is thrown. */
    private function findOutcome(
        SocialAccount $account,
        string $mediaId,
    ): true|SocialMediaRefusedException|SocialNetworkUnreachableException|null {
        $request = ApiRequestModel::get($account->getServiceUrl() . self::PROCESSED . rawurlencode($mediaId));
        try {
            $status = $this->mastodon->writeAs($account, $request, MastodonAccountApi::MEDIA_SCOPE)->status;
        } catch (SocialPostRefusedException $exception) {
            return new SocialMediaRefusedException($exception->getMessage(), 0, $exception);
        } catch (SocialPostNotFoundException $exception) {
            return new SocialNetworkUnreachableException(
                'Mastodon no longer has the uploaded file. Send again to upload it anew.',
                previous: $exception,
            );
        }

        return Response::HTTP_PARTIAL_CONTENT === $status ? null : true;
    }

    private static function requireId(mixed $id): string
    {
        return \is_string($id) ? $id : throw new SocialNetworkUnreachableException(
            'Mastodon gave no id for an uploaded file.',
        );
    }
}
