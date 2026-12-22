<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky;

use App\Entity\SocialAccount;
use App\Service\Outbound\Fetch\Model\ApiResponseModel;
use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\ImageFitter\ImageFitterInterface;
use App\Service\Outbound\Image\Support\ImageMagicBytes;
use App\Service\Social\Bluesky\Support\BlueskyBlob;
use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Publishing\Model\PostEmbed\LinkEmbedModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Social\Exception\SocialNetworkUnavailableException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;

/** The images embed a Bluesky post carries: each image fitted under the blob cap and uploaded once per account. */
final readonly class BlueskyImageEmbeds
{
    private const string IMAGES_EMBED = 'app.bsky.embed.images';
    private const string UPLOAD_BLOB = '/xrpc/com.atproto.repo.uploadBlob';
    private const int UNREFERENCED_BLOB_KEEP_SECONDS = 1800;

    public function __construct(
        private BlueskySessions $sessions,
        private ImageFitterInterface $fitter,
        private MediaUploadMemory $uploads,
    ) {
    }

    /** @throws SocialMediaRefusedException */
    public function assertMediaAllowed(PublicationModel $publication): void
    {
        $carriesFiles = [] !== $publication->media || null !== $publication->video;
        if ($carriesFiles && $publication->embed instanceof LinkEmbedModel) {
            throw new SocialMediaRefusedException('A post that shares a link takes no files.');
        }
        $limits = BlueskyComposerDefaults::buildMediaLimits();
        if (null !== $publication->video) {
            $limits->assertAllowsVideo($publication->video);
        }
        $limits->assertAllowsMedia($publication->media);
    }

    /**
     * @param list<MediaAttachmentModel> $media
     *
     * @return array{'$type': string, images: list<array<string, mixed>>}
     */
    public function prepareImages(SocialAccount $account, array $media): array
    {
        $images = [];
        foreach ($media as $attachment) {
            $images[] = [
                'image' => $this->ensureUploaded($account, $attachment),
                'alt' => $attachment->altText,
                'aspectRatio' => ['width' => $attachment->media->width, 'height' => $attachment->media->height],
            ];
        }

        return ['$type' => self::IMAGES_EMBED, 'images' => $images];
    }

    /** @return array<mixed> */
    private function ensureUploaded(SocialAccount $account, MediaAttachmentModel $attachment): array
    {
        $upload = function () use ($account, $attachment): array {
            try {
                $fitted = $this->fitter->fitWithin(
                    $attachment->media->bytes,
                    BlueskyComposerDefaults::buildMediaLimits()->toImageCaps(),
                );
            } catch (ImageProcessingException $exception) {
                throw new SocialMediaRefusedException('This image cannot be fitted for Bluesky.', 0, $exception);
            }
            $mimeType = ImageMagicBytes::detectType($fitted) ?? $attachment->media->mimeType;
            $answer = SocialNetworkUnavailableException::whileUploading(
                fn (): ApiResponseModel => $this->sessions->uploadAs($account, self::UPLOAD_BLOB, $fitted, $mimeType),
            );

            return BlueskyBlob::parse($answer->json()['blob'] ?? null)
                ?? throw new SocialNetworkUnreachableException('Bluesky gave no blob for an uploaded image.');
        };

        return $this->uploads->ensureUploaded(
            $account,
            $attachment->uploadKey(),
            $upload,
            self::UNREFERENCED_BLOB_KEEP_SECONDS,
        );
    }
}
