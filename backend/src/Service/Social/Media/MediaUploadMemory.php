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
     * @return array<string, mixed>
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
            return array_filter($remembered, \is_string(...), ARRAY_FILTER_USE_KEY);
        }

        $reference = $upload();
        $this->uploads->save($item->set($reference)->expiresAfter($keepSeconds));

        return $reference;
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
