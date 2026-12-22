<?php

declare(strict_types=1);

namespace App\Service\Social\Media;

use App\Entity\SocialAccount;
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
     * @return array<mixed>
     */
    public function ensureUploaded(
        SocialAccount $account,
        string $uploadKey,
        \Closure $upload,
        int $keepSeconds,
    ): array {
        $item = $this->uploads->getItem($this->buildCacheKey($account, $uploadKey));
        $remembered = $item->get();
        if (\is_array($remembered)) {
            return $remembered;
        }

        $reference = $upload();
        $this->remember($account, $uploadKey, $reference, $keepSeconds);

        return $reference;
    }

    /**
     * Replaces what is remembered for the upload, kept for $keepSeconds from now.
     *
     * @param array<mixed> $reference
     */
    public function remember(SocialAccount $account, string $uploadKey, array $reference, int $keepSeconds): void
    {
        $item = $this->uploads->getItem($this->buildCacheKey($account, $uploadKey));
        $this->uploads->save($item->set($reference)->expiresAfter($keepSeconds));
    }

    public function forget(SocialAccount $account, string $uploadKey): void
    {
        $this->uploads->deleteItem($this->buildCacheKey($account, $uploadKey));
    }

    private function buildCacheKey(SocialAccount $account, string $uploadKey): string
    {
        return sprintf('%d.%s', $account->requireId(), hash('xxh128', $uploadKey));
    }
}
