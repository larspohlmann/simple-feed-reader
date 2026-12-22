<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky\Pass\VideoSource;

use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\Model\StagedVideoModel;
use Symfony\Component\Filesystem\Exception\IOException;

/** A staged video, never read whole: only the part asked for is in memory. */
final readonly class FileVideoSource implements VideoSourceInterface
{
    public function __construct(private StagedVideoModel $video)
    {
    }

    public function uploadKey(): string
    {
        return $this->video->id;
    }

    public function name(): string
    {
        $extension = match ($this->mimeType()) {
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            default => 'mp4',
        };

        return $this->video->id . '.' . $extension;
    }

    public function mimeType(): string
    {
        return $this->video->mimeType;
    }

    public function sizeBytes(): int
    {
        return $this->video->sizeBytes;
    }

    public function dimensions(): ?array
    {
        return $this->video->facts->dimensions();
    }

    public function readPart(int $offset, int $length): string
    {
        $path = $this->video->path;
        $expected = max(0, min($length, $this->sizeBytes() - $offset));
        $part = is_readable($path) ? file_get_contents($path, offset: $offset, length: $expected) : false;
        if (false === $part || \strlen($part) !== $expected) {
            clearstatcache(true, $path);
            throw is_file($path)
                ? new IOException('The staged video cannot be read.', path: $path)
                : StagedMediaNotFoundException::fromUnreadableVideo();
        }

        return $part;
    }
}
