<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky\Pass\VideoSource;

use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use Symfony\Component\Filesystem\Exception\IOException;

/** What Bluesky's video service is sent, read one part at a time. */
interface VideoSourceInterface
{
    public function uploadKey(): string;

    public function name(): string;

    public function mimeType(): string;

    public function sizeBytes(): int;

    /** @return array{width: int, height: int}|null null when unknown */
    public function dimensions(): ?array;

    /**
     * @return string $length bytes from $offset, or as many as sizeBytes() leaves after it
     *
     * @throws StagedMediaNotFoundException when the file behind the source is gone
     * @throws IOException
     */
    public function readPart(int $offset, int $length): string;
}
