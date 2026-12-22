<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Model;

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
        $fields = json_decode($entry, true);
        if (!\is_array($fields)) {
            return null;
        }
        $mimeType = $fields['mimeType'] ?? null;
        $sizeBytes = $fields['sizeBytes'] ?? null;
        if (!\is_string($mimeType) || !\is_int($sizeBytes)) {
            return null;
        }
        $facts = new VideoFactsModel(
            self::parseNumber($fields['width'] ?? null),
            self::parseNumber($fields['height'] ?? null),
            self::parseNumber($fields['durationMs'] ?? null),
        );

        return new self($id, $ownerId, $mimeType, $path, $sizeBytes, $facts);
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

    private static function parseNumber(mixed $value): ?int
    {
        return \is_int($value) ? $value : null;
    }
}
