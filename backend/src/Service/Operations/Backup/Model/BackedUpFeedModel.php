<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Model;

/** What the entry lines need of their feed, held as plain values: the walk clear()s the entity manager. */
final readonly class BackedUpFeedModel
{
    public function __construct(
        public string $url,
        public ?\DateTimeImmutable $markedReadUntil,
    ) {
    }
}
