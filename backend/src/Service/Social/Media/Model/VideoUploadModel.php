<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Model;

/** A video on its way to our disk; the type is null until it is finished. */
final readonly class VideoUploadModel
{
    public const int CHUNK_BYTES = 8_000_000;

    public function __construct(
        public string $id,
        public int $ownerId,
        public VideoFactsModel $facts,
        public \DateTimeImmutable $expiresAt,
        public ?string $mimeType,
    ) {
    }

    /** Null when the entry is not one this class wrote. */
    public static function parseStoreEntry(string $id, int $ownerId, string $entry): ?self
    {
        $fields = json_decode($entry, true);
        if (!\is_array($fields)) {
            return null;
        }
        $sizeBytes = $fields['sizeBytes'] ?? null;
        $expiresAt = $fields['expiresAt'] ?? null;
        $mimeType = $fields['mimeType'] ?? null;
        if (!\is_int($sizeBytes) || !\is_int($expiresAt) || !(null === $mimeType || \is_string($mimeType))) {
            return null;
        }
        $facts = new VideoFactsModel(
            $sizeBytes,
            self::parseNumber($fields['width'] ?? null),
            self::parseNumber($fields['height'] ?? null),
            self::parseNumber($fields['durationMs'] ?? null),
        );

        return new self($id, $ownerId, $facts, new \DateTimeImmutable('@' . $expiresAt), $mimeType);
    }

    public function toStoreEntry(): string
    {
        return json_encode([
            'sizeBytes' => $this->facts->sizeBytes,
            'width' => $this->facts->width,
            'height' => $this->facts->height,
            'durationMs' => $this->facts->durationMs,
            'expiresAt' => $this->expiresAt->getTimestamp(),
            'mimeType' => $this->mimeType,
        ], \JSON_THROW_ON_ERROR);
    }

    public function countChunks(): int
    {
        return intdiv($this->facts->sizeBytes + self::CHUNK_BYTES - 1, self::CHUNK_BYTES);
    }

    public function hasChunk(int $number): bool
    {
        return $number >= 1 && $number <= $this->countChunks();
    }

    public function expectedChunkBytes(int $number): int
    {
        return min(self::CHUNK_BYTES, $this->facts->sizeBytes - ($number - 1) * self::CHUNK_BYTES);
    }

    public function isExpiredAt(\DateTimeImmutable $moment): bool
    {
        return $moment >= $this->expiresAt;
    }

    #[\NoDiscard]
    public function withExpiresAt(\DateTimeImmutable $expiresAt): self
    {
        return clone($this, ['expiresAt' => $expiresAt]);
    }

    #[\NoDiscard]
    public function withMimeType(string $mimeType): self
    {
        return clone($this, ['mimeType' => $mimeType]);
    }

    private static function parseNumber(mixed $value): ?int
    {
        return \is_int($value) ? $value : null;
    }
}
