<?php

declare(strict_types=1);

namespace App\Service\Curation\StoryAi\Model;

/** How much work is waiting, and since when the longest-waiting item has been due. */
final readonly class DueWorkModel
{
    public function __construct(
        public int $count,
        public ?\DateTimeImmutable $oldestDueSince,
    ) {
    }

    public static function none(): self
    {
        return new self(0, null);
    }

    #[\NoDiscard]
    public function plus(self $other): self
    {
        return new self($this->count + $other->count, self::earlier($this->oldestDueSince, $other->oldestDueSince));
    }

    private static function earlier(?\DateTimeImmutable $left, ?\DateTimeImmutable $right): ?\DateTimeImmutable
    {
        if ($left === null || $right === null) {
            return $left ?? $right;
        }

        return min($left, $right);
    }
}
