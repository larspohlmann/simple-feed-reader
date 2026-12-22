<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Service\Outbound\Fetch\Exception\UploadUnreadableException;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Publishing\Model\VideoAttachmentModel;
use Symfony\Component\Mime\Exception\InvalidArgumentException as MimeInvalidArgumentException;
use Symfony\Component\Mime\MimeTypesInterface;
use Symfony\Component\Mime\Part\DataPart;

/** Streams a publication's staged video to the account's instance. */
final readonly class MastodonVideoUploads
{
    private const float TRANSFER_SECONDS = 180.0;

    public function __construct(
        private MastodonUploadedMedia $uploadedMedia,
        private MimeTypesInterface $mimeTypes,
    ) {
    }

    /**
     * @return string the instance's media id, ready to post
     *
     * @throws StagedMediaNotFoundException when the staged file cannot be read
     */
    public function ensureUploaded(SocialAccount $account, VideoAttachmentModel $video): string
    {
        try {
            return $this->uploadedMedia->ensureReady(
                $account,
                $video->uploadKey(),
                fn (): ApiRequestModel => MastodonUploadedMedia::buildUploadRequest(
                    $account,
                    $this->buildFile($video),
                    $video->altText,
                )->transferringUpTo(self::TRANSFER_SECONDS),
            );
        } catch (UploadUnreadableException | MimeInvalidArgumentException $exception) {
            throw new StagedMediaNotFoundException(
                'The staged video can no longer be read. Add it again.',
                previous: $exception,
            );
        }
    }

    public function forget(SocialAccount $account, VideoAttachmentModel $video): void
    {
        $this->uploadedMedia->forget($account, $video->uploadKey());
    }

    private function buildFile(VideoAttachmentModel $video): DataPart
    {
        $mimeType = $video->video->mimeType;
        $extension = $this->mimeTypes->getExtensions($mimeType)[0] ?? 'mp4';

        return DataPart::fromPath($video->video->path, 'video.' . $extension, $mimeType);
    }
}
