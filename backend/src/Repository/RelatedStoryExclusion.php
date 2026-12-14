<?php

declare(strict_types=1);

namespace App\Repository;

/** What a related-articles list leaves out: the article or link asked about, with its copies. */
final readonly class RelatedStoryExclusion
{
    public function __construct(
        public ?int $entryId,
        public ?string $urlHash,
        public ?int $itemId,
        public ?string $crossPostHash,
        public ?int $sharedLinkId,
    ) {
    }

    public static function forEntry(int $entryId, ?string $urlHash, ?int $itemId, ?string $crossPostHash): self
    {
        return new self($entryId, $urlHash, $itemId, $crossPostHash, null);
    }

    public static function forLink(string $urlHash, ?int $sharedLinkId): self
    {
        return new self(null, $urlHash, null, null, $sharedLinkId);
    }
}
