<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Outbound\Fetch\Exception\UploadUnreadableException;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Fetch\Model\ApiResponseModel;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Model\VideoAttachmentModel;
use App\Service\Social\Social\Exception\SocialNetworkUnavailableException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Exception\InvalidArgumentException as MimeInvalidArgumentException;
use Symfony\Component\Mime\MimeTypesInterface;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

/** Streams a publication's staged video to the account's instance, uploaded once and awaited until processed. */
final readonly class MastodonVideoUploads
{
    private const string MEDIA = '/api/v2/media';
    private const int UNATTACHED_MEDIA_KEEP_SECONDS = 21600;
    private const float TRANSFER_SECONDS = 180.0;

    public function __construct(
        private MastodonAccountApi $mastodon,
        private MediaUploadMemory $uploads,
        private MimeTypesInterface $mimeTypes,
        private MastodonMediaReadiness $readiness,
    ) {
    }

    /**
     * @return string the instance's media id, ready to post
     *
     * @throws SocialPostRefusedException carrying the instance's reason for not taking the upload
     * @throws SocialMediaRefusedException when the instance cannot process the video
     * @throws MediaStillProcessingException when it is not processed after 30 seconds; a retry resumes it
     * @throws StagedMediaNotFoundException when the staged file cannot be read
     */
    public function ensureUploaded(SocialAccount $account, VideoAttachmentModel $video): string
    {
        $reference = $this->uploads->ensureUploaded(
            $account,
            $video->uploadKey(),
            fn (): array => $this->upload($account, $video),
            self::UNATTACHED_MEDIA_KEEP_SECONDS,
        );
        $id = self::requireId($reference['id'] ?? null);
        if (true === ($reference['processing'] ?? false)) {
            $this->awaitProcessed($account, $video, $id);
        }

        return $id;
    }

    public function forget(SocialAccount $account, VideoAttachmentModel $video): void
    {
        $this->uploads->forget($account, $video->uploadKey());
    }

    private function awaitProcessed(SocialAccount $account, VideoAttachmentModel $video, string $id): void
    {
        try {
            $this->readiness->awaitReady($account, $id);
        } catch (SocialMediaRefusedException $exception) {
            $this->forget($account, $video);

            throw $exception;
        } catch (SocialPostNotFoundException $exception) {
            $this->forget($account, $video);

            throw new SocialNetworkUnreachableException(
                'Mastodon no longer has the uploaded video. Send again to upload it anew.',
                previous: $exception,
            );
        }
    }

    /** @return array{id: string, processing: bool} */
    private function upload(SocialAccount $account, VideoAttachmentModel $video): array
    {
        $answer = $this->sendFile($account, $video);

        return [
            'id' => self::requireId(JsonNodeModel::fromValue($answer->json())->string('id')),
            'processing' => Response::HTTP_ACCEPTED === $answer->status,
        ];
    }

    private function sendFile(SocialAccount $account, VideoAttachmentModel $video): ApiResponseModel
    {
        try {
            $request = ApiRequestModel::postStreamedForm(
                $account->getServiceUrl() . self::MEDIA,
                $this->buildForm($video),
            )->transferringUpTo(self::TRANSFER_SECONDS);

            return SocialNetworkUnavailableException::whileUploading(
                fn (): ApiResponseModel
                    => $this->mastodon->writeAs($account, $request, MastodonAccountApi::MEDIA_SCOPE),
            );
        } catch (UploadUnreadableException | MimeInvalidArgumentException $exception) {
            throw new StagedMediaNotFoundException(
                'The staged video can no longer be read. Add it again.',
                previous: $exception,
            );
        }
    }

    private function buildForm(VideoAttachmentModel $video): FormDataPart
    {
        $mimeType = $video->video->mimeType;
        $extension = $this->mimeTypes->getExtensions($mimeType)[0] ?? 'mp4';

        return new FormDataPart([
            'file' => DataPart::fromPath($video->video->path, 'video.' . $extension, $mimeType),
            ...('' === $video->altText ? [] : ['description' => $video->altText]),
        ]);
    }

    private static function requireId(mixed $id): string
    {
        return \is_string($id) ? $id : throw new SocialNetworkUnreachableException(
            'Mastodon gave no id for an uploaded video.',
        );
    }
}
