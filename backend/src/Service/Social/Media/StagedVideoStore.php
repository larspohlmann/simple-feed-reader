<?php

declare(strict_types=1);

namespace App\Service\Social\Media;

use App\Service\Social\Media\Model\StagedVideoModel;
use Psr\Clock\ClockInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

/**
 * Videos as <directory>/<ownerId>/<id>/, each the video and, written last, its facts.json; without facts it is none.
 * An entry is kept for a day from its modification time; an id that is unknown, expired or someone else's is absent.
 */
final readonly class StagedVideoStore
{
    private const int LIFETIME_SECONDS = 86_400;

    public function __construct(
        private Filesystem $filesystem,
        private ClockInterface $clock,
        private string $directory,
    ) {
    }

    /** Makes the entry and names the file to write the video to; saveVideo() then makes it findable. */
    public function prepareVideoPath(int $ownerId, string $id): string
    {
        $entry = $this->entryDirectory($ownerId, $id);
        $this->filesystem->mkdir($entry);

        return $entry . '/video';
    }

    public function saveVideo(StagedVideoModel $video): void
    {
        $facts = $this->entryDirectory($video->ownerId, $video->id) . '/facts.json';
        $this->filesystem->dumpFile($facts, $video->toStoreEntry());
    }

    public function findVideo(int $ownerId, string $id): ?StagedVideoModel
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $entry = $this->entryDirectory($ownerId, $id);
        if ($this->isExpired($entry) || !is_file($entry . '/facts.json')) {
            return null;
        }

        return StagedVideoModel::parseStoreEntry(
            $id,
            $ownerId,
            $entry . '/video',
            $this->filesystem->readFile($entry . '/facts.json'),
        );
    }

    public function removeVideo(int $ownerId, string $id): void
    {
        $this->filesystem->remove($this->entryDirectory($ownerId, $id));
    }

    public function countStagedBytes(int $ownerId): int
    {
        $bytes = 0;
        foreach ($this->listDirectories($this->directory . '/' . $ownerId) as $entry) {
            $bytes += $this->findVideo($ownerId, basename($entry))->sizeBytes ?? 0;
        }

        return $bytes;
    }

    /** Null where the host does not tell. */
    public function measureFreeBytes(): ?float
    {
        $this->filesystem->mkdir($this->directory);
        $free = disk_free_space($this->directory);

        return false === $free ? null : $free;
    }

    /**
     * Goes on past what cannot be read or removed, and reports it at the end.
     *
     * @throws IOException
     */
    public function pruneExpired(): int
    {
        $pruned = 0;
        $failure = null;
        foreach ($this->listDirectories($this->directory) as $owner) {
            try {
                $entries = $this->listDirectories($owner);
            } catch (IOException $exception) {
                $failure = $exception;
                continue;
            }
            foreach (array_filter($entries, $this->isExpired(...)) as $entry) {
                // Not only IOException: remove() lets an unreadable directory out as UnexpectedValueException.
                try {
                    $this->filesystem->remove($entry);
                    ++$pruned;
                } catch (\Exception $exception) {
                    $failure = $exception;
                }
            }
        }
        if (null !== $failure) {
            throw new IOException('Not every expired video could be removed.', previous: $failure);
        }

        return $pruned;
    }

    private function entryDirectory(int $ownerId, string $id): string
    {
        return $this->directory . '/' . $ownerId . '/' . $id;
    }

    private function isExpired(string $entry): bool
    {
        clearstatcache(true, $entry);
        $modifiedAt = is_dir($entry) ? filemtime($entry) : false;

        return false !== $modifiedAt && $this->clock->now()->getTimestamp() >= $modifiedAt + self::LIFETIME_SECONDS;
    }

    /**
     * @return list<string> the paths
     *
     * @throws IOException
     */
    private function listDirectories(string $parent): array
    {
        if (!file_exists($parent)) {
            return [];
        }
        $names = is_dir($parent) && is_readable($parent) ? scandir($parent) : false;
        if (false === $names) {
            throw new IOException('The video directory cannot be read.', path: $parent);
        }

        $children = array_map(
            static fn (string $name): string => $parent . '/' . $name,
            array_values(array_diff($names, ['.', '..'])),
        );

        return array_values(array_filter($children, is_dir(...)));
    }
}
