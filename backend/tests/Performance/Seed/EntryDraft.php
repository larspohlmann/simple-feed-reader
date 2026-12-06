<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/** One entry before it has an id: where and when it lands, and which shared keys it carries. */
final readonly class EntryDraft
{
    public function __construct(
        public int $secondsAgo,
        public int $feedId,
        public int $ordinal,
        public ?int $parentOrdinal,
        public ?int $canonicalItemId,
        public ?EntryLink $link,
        public ?int $articleKey,
        public ?int $publishedLagSeconds,
    ) {
    }

    public function isReply(): bool
    {
        return $this->parentOrdinal !== null;
    }

    public static function compareByAge(self $left, self $right): int
    {
        return [$right->secondsAgo, $left->feedId, $left->ordinal]
            <=> [$left->secondsAgo, $right->feedId, $right->ordinal];
    }
}
