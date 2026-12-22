<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Fetch\Model\ApiResponseModel;
use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\ImageFitter\ImageFitterInterface;
use App\Service\Outbound\Image\Support\ImageMagicBytes;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Publishing\Model\MediaLimitsModel;
use App\Service\Social\Social\Exception\SocialNetworkUnavailableException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\MimeTypesInterface;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

/** Puts a publication's images on the account's instance, each fitted under the instance's caps and uploaded once. */
final readonly class MastodonMediaUploads
{
    private const string MEDIA = '/api/v2/media';
    private const int UNATTACHED_MEDIA_KEEP_SECONDS = 21600;
    private const float UPLOAD_TIMEOUT_SECONDS = 30.0;

    public function __construct(
        private MastodonAccountApi $mastodon,
        private ImageFitterInterface $fitter,
        private MediaUploadMemory $uploads,
        private MimeTypesInterface $mimeTypes,
        private MastodonMediaReadiness $readiness,
    ) {
    }

    /**
     * @param list<MediaAttachmentModel> $media
     *
     * @return list<string> the instance's media ids, in the order of $media
     *
     * @throws SocialMediaRefusedException
     * @throws MediaStillProcessingException
     */
    public function uploadAll(SocialAccount $account, array $media, MediaLimitsModel $limits): array
    {
        $ids = [];
        foreach ($media as $attachment) {
            $reference = $this->uploads->ensureUploaded(
                $account,
                $attachment->uploadKey(),
                fn (): array => $this->upload($account, $attachment, $limits),
                self::UNATTACHED_MEDIA_KEEP_SECONDS,
            );
            $id = self::requireId($reference['id'] ?? null);
            if (true === ($reference['processing'] ?? false)) {
                $this->readiness->awaitReady($account, $id);
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /** @param list<MediaAttachmentModel> $media */
    public function forgetAll(SocialAccount $account, array $media): void
    {
        foreach ($media as $attachment) {
            $this->uploads->forget($account, $attachment->uploadKey());
        }
    }

    private static function requireId(mixed $id): string
    {
        return \is_string($id) ? $id : throw new SocialNetworkUnreachableException(
            'Mastodon gave no id for an uploaded image.',
        );
    }

    /** @return array<string, mixed> */
    private function upload(SocialAccount $account, MediaAttachmentModel $attachment, MediaLimitsModel $limits): array
    {
        try {
            $fitted = $attachment->media->animated
                ? $attachment->media->bytes
                : $this->fitter->fitWithin($attachment->media->bytes, $limits->toImageCaps());
        } catch (ImageProcessingException $exception) {
            throw new SocialMediaRefusedException('This image cannot be fitted for Mastodon.', 0, $exception);
        }
        $mimeType = ImageMagicBytes::detectType($fitted) ?? $attachment->media->mimeType;
        $extension = $this->mimeTypes->getExtensions($mimeType)[0] ?? 'img';
        $fields = [
            'file' => new DataPart($fitted, 'image.' . $extension, $mimeType),
            ...('' === $attachment->altText ? [] : ['description' => $attachment->altText]),
        ];
        $request = ApiRequestModel::postStreamedForm($account->getServiceUrl() . self::MEDIA, new FormDataPart($fields))
            ->waitingUpTo(self::UPLOAD_TIMEOUT_SECONDS);
        $answer = SocialNetworkUnavailableException::whileUploading(
            fn (): ApiResponseModel
                => $this->mastodon->writeAs($account, $request, MastodonAccountApi::MEDIA_SCOPE),
        );
        $id = JsonNodeModel::fromValue($answer->json())->string('id');

        return [
            'id' => self::requireId($id),
            'processing' => Response::HTTP_ACCEPTED === $answer->status,
        ];
    }
}
