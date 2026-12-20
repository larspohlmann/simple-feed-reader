<?php

declare(strict_types=1);

namespace App\Service\Social\Media;

use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\Model\StagedMediaModel;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/** Holds staged media for a day; an id that is unknown, expired or someone else's reads as absent. */
final readonly class StagedMediaStore
{
    public function __construct(
        #[Target('social.staged_media.cache')]
        private CacheItemPoolInterface $stagedMedia,
    ) {
    }

    public function saveMedia(StagedMediaModel $media): void
    {
        $item = $this->stagedMedia->getItem($this->keyFor($media->id));
        $this->stagedMedia->save($item->set($media));
    }

    /** @throws StagedMediaNotFoundException */
    public function requireOwned(int $ownerId, string $id): StagedMediaModel
    {
        $media = $this->stagedMedia->getItem($this->keyFor($id))->get();
        if (!$media instanceof StagedMediaModel || $media->ownerId !== $ownerId) {
            throw new StagedMediaNotFoundException('No staged media ' . $id . '.');
        }

        return $media;
    }

    private function keyFor(string $id): string
    {
        return 'staged_media.' . hash('xxh128', $id);
    }
}
