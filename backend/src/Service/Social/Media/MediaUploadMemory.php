<?php

declare(strict_types=1);

namespace App\Service\Social\Media;

use App\Entity\SocialAccount;
use App\Service\Social\Media\Model\StagedMediaModel;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/** Remembers the reference a network gave each staged image for as long as the network keeps it, so a retried post never uploads it twice. */
final readonly class MediaUploadMemory
{
    public function __construct(
        #[Target('social.media_uploads.cache')]
        private CacheItemPoolInterface $uploads,
    ) {
    }

    /**
     * @param \Closure(): array<string, mixed> $upload
     * @return array<string, mixed>
     */
    public function ensureUploaded(
        SocialAccount $account,
        StagedMediaModel $media,
        \Closure $upload,
        int $keepSeconds,
    ): array
    {
        $item = $this->uploads->getItem(sprintf('%d.%s', $account->requireId(), hash('xxh128', $media->id)));
        $remembered = $item->get();
        if (\is_array($remembered)) {
            return array_filter($remembered, \is_string(...), ARRAY_FILTER_USE_KEY);
        }

        $reference = $upload();
        $this->uploads->save($item->set($reference)->expiresAfter($keepSeconds));

        return $reference;
    }
}
