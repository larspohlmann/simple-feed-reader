<?php

declare(strict_types=1);

namespace App\Service\Social\Media;

use App\Service\Social\Media\Exception\VideoUploadIncompleteException;
use App\Service\Social\Media\Model\VideoUploadModel;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Staged videos as <directory>/<ownerId>/<uploadId>/: facts.json, the video, and a marker for each whole chunk.
 * An id becomes part of a path, so a caller checks that one from outside is a UUID.
 */
final readonly class VideoFiles
{
    public function __construct(
        private Filesystem $filesystem,
        private string $directory,
    ) {
    }

    public function saveUpload(VideoUploadModel $upload): void
    {
        $facts = $this->uploadDirectory($upload->ownerId, $upload->id) . '/facts.json';
        $this->filesystem->dumpFile($facts, $upload->toStoreEntry());
    }

    public function findUpload(int $ownerId, string $id): ?VideoUploadModel
    {
        $facts = $this->uploadDirectory($ownerId, $id) . '/facts.json';

        return is_file($facts)
            ? VideoUploadModel::parseStoreEntry($id, $ownerId, $this->filesystem->readFile($facts))
            : null;
    }

    /**
     * @return list<int>
     *
     * @throws IOException
     */
    public function listOwnerIds(): array
    {
        return array_map(intval(...), $this->listDirectories($this->directory));
    }

    /**
     * @return list<string>
     *
     * @throws IOException
     */
    public function listUploadIds(int $ownerId): array
    {
        return $this->listDirectories($this->directory . '/' . $ownerId);
    }

    public function removeUpload(int $ownerId, string $id): void
    {
        $this->filesystem->remove($this->uploadDirectory($ownerId, $id));
    }

    /**
     * The marker goes first and comes back last, so an interrupted write never counts.
     *
     * @param resource $body
     *
     * @throws VideoUploadIncompleteException
     */
    public function writeChunk(VideoUploadModel $upload, int $number, mixed $body): void
    {
        $marker = $this->chunkMarker($upload, $number);
        $this->filesystem->remove($marker);
        $this->filesystem->mkdir(\dirname($marker));

        $path = $this->videoPath($upload);
        $video = fopen($path, 'c+b');
        if (false === $video) {
            throw new IOException('The video cannot be written.', path: $path);
        }
        $expected = $upload->expectedChunkBytes($number);
        fseek($video, ($number - 1) * VideoUploadModel::CHUNK_BYTES);
        $written = stream_copy_to_stream($body, $video, $expected);
        $excess = fread($body, 1);
        if (!fclose($video)) {
            throw new IOException('The video cannot be written.', path: $path);
        }
        if ($written !== $expected || '' !== $excess) {
            throw new VideoUploadIncompleteException('Chunk ' . $number . ' must hold ' . $expected . ' bytes.');
        }

        $this->filesystem->touch($marker);
    }

    public function hasEveryChunk(VideoUploadModel $upload): bool
    {
        for ($number = 1; $number <= $upload->countChunks(); ++$number) {
            if (!is_file($this->chunkMarker($upload, $number))) {
                return false;
            }
        }

        return true;
    }

    public function videoPath(VideoUploadModel $upload): string
    {
        return $this->uploadDirectory($upload->ownerId, $upload->id) . '/video';
    }

    /** Null where the host does not tell. */
    public function measureFreeBytes(): ?float
    {
        $this->filesystem->mkdir($this->directory);
        $free = disk_free_space($this->directory);

        return false === $free ? null : $free;
    }

    /** Null when the directory is gone. */
    public function findModificationTime(int $ownerId, string $id): ?int
    {
        $directory = $this->uploadDirectory($ownerId, $id);
        clearstatcache(true, $directory);
        $modifiedAt = is_dir($directory) ? filemtime($directory) : false;

        return false === $modifiedAt ? null : $modifiedAt;
    }

    private function uploadDirectory(int $ownerId, string $id): string
    {
        return $this->directory . '/' . $ownerId . '/' . $id;
    }

    private function chunkMarker(VideoUploadModel $upload, int $number): string
    {
        return $this->uploadDirectory($upload->ownerId, $upload->id) . '/chunks/' . $number;
    }

    /**
     * @return list<string>
     *
     * @throws IOException
     */
    private function listDirectories(string $parent): array
    {
        if (!file_exists($parent)) {
            return [];
        }
        if (!is_dir($parent) || !is_readable($parent)) {
            throw new IOException('The video directory cannot be read.', path: $parent);
        }
        $names = scandir($parent);
        if (false === $names) {
            throw new IOException('The video directory cannot be read.', path: $parent);
        }

        return array_values(array_filter(
            $names,
            static fn (string $name): bool => '.' !== $name && '..' !== $name && is_dir($parent . '/' . $name),
        ));
    }
}
