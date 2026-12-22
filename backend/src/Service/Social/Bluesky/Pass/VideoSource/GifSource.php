<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky\Pass\VideoSource;

use App\Service\Social\Publishing\Model\MediaAttachmentModel;

final readonly class GifSource implements VideoSourceInterface
{
    public function __construct(private MediaAttachmentModel $gif)
    {
    }

    public function uploadKey(): string
    {
        return $this->gif->uploadKey();
    }

    public function name(): string
    {
        return $this->gif->media->id . '.gif';
    }

    public function mimeType(): string
    {
        return 'image/gif';
    }

    public function sizeBytes(): int
    {
        return \strlen($this->gif->media->bytes);
    }

    public function dimensions(): array
    {
        return ['width' => $this->gif->media->width, 'height' => $this->gif->media->height];
    }

    public function readPart(int $offset, int $length): string
    {
        return substr($this->gif->media->bytes, $offset, $length);
    }
}
