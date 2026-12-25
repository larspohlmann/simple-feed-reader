<?php

declare(strict_types=1);

namespace App\Dto\Entry;

/** The path names the list; `until` is the moment that list was asked for. */
final readonly class MarkListReadRequest
{
    public function __construct(
        public \DateTimeImmutable $until,
    ) {
    }
}
