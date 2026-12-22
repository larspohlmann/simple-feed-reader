<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Model;

use App\Service\Foundation\Json\Model\JsonNodeModel;

final readonly class StagedVideoModel
{
    public function __construct(
        public string $id,
        public int $ownerId,
        public string $mimeType,
        public string $path,
        public int $sizeBytes,
        public VideoFactsModel $facts,
    ) {
    }

    /** Null when the entry is not one this class wrote. */
    public static function parseStoreEntry(string $id, int $ownerId, string $path, string $entry): ?self
    {
        $fields = JsonNodeModel::fromValue(json_decode($entry, true));
        $mimeType = $fields->text('mimeType');
        $sizeBytes = $fields->int('sizeBytes');
        if (null === $mimeType || null === $sizeBytes) {
            return null;
        }
        $facts = new VideoFactsModel($fields->int('width'), $fields->int('height'), $fields->int('durationMs'));

        return new self($id, $ownerId, $mimeType, $path, $sizeBytes, $facts);
    }

    public function fileExtension(): string
    {
        return match ($this->mimeType) {
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            default => 'mp4',
        };
    }

    public function toStoreEntry(): string
    {
        return json_encode([
            'mimeType' => $this->mimeType,
            'sizeBytes' => $this->sizeBytes,
            'width' => $this->facts->width,
            'height' => $this->facts->height,
            'durationMs' => $this->facts->durationMs,
        ], \JSON_THROW_ON_ERROR);
    }
}
