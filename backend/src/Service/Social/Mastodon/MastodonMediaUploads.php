<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\ImageFitter\ImageFitterInterface;
use App\Service\Outbound\Image\Support\ImageMagicBytes;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Publishing\Model\MediaLimitsModel;
use Symfony\Component\Mime\MimeTypesInterface;
use Symfony\Component\Mime\Part\DataPart;

/** Puts a publication's images on the account's instance, each fitted under the instance's caps. */
final readonly class MastodonMediaUploads
{
    private const float UPLOAD_TIMEOUT_SECONDS = 30.0;

    public function __construct(
        private MastodonUploadedMedia $uploadedMedia,
        private ImageFitterInterface $fitter,
        private MimeTypesInterface $mimeTypes,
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
            $ids[] = $this->uploadedMedia->ensureReady(
                $account,
                $attachment->uploadKey(),
                fn (): ApiRequestModel => $this->buildRequest($account, $attachment, $limits),
            );
        }

        return $ids;
    }

    /** @param list<MediaAttachmentModel> $media */
    public function forgetAll(SocialAccount $account, array $media): void
    {
        foreach ($media as $attachment) {
            $this->uploadedMedia->forget($account, $attachment->uploadKey());
        }
    }

    private function buildRequest(
        SocialAccount $account,
        MediaAttachmentModel $attachment,
        MediaLimitsModel $limits,
    ): ApiRequestModel {
        try {
            $fitted = $attachment->media->animated
                ? $attachment->media->bytes
                : $this->fitter->fitWithin($attachment->media->bytes, $limits->toImageCaps());
        } catch (ImageProcessingException $exception) {
            throw new SocialMediaRefusedException('This image cannot be fitted for Mastodon.', 0, $exception);
        }
        $mimeType = ImageMagicBytes::detectType($fitted) ?? $attachment->media->mimeType;
        $extension = $this->mimeTypes->getExtensions($mimeType)[0] ?? 'img';
        $file = new DataPart($fitted, 'image.' . $extension, $mimeType);

        return MastodonUploadedMedia::buildUploadRequest($account, $file, $attachment->altText)
            ->waitingUpTo(self::UPLOAD_TIMEOUT_SECONDS);
    }
}
