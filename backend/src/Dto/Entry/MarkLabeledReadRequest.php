<?php

declare(strict_types=1);

namespace App\Dto\Entry;

/** The path names the label, or all of them, so `until`, the moment the list was last on screen, is the whole request. */
final readonly class MarkLabeledReadRequest
{
    public function __construct(
        public \DateTimeImmutable $until,
    ) {
    }
}
