<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Factory;

use App\Entity\BackedUpReadMark;
use App\Entity\Entry;
use App\Entity\EntryMarks;
use App\Entity\EntryState;
use App\Entity\User;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use Psr\Clock\ClockInterface;

final readonly class RestoredEntryStateFactory
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public function create(User $user, Entry $entry, EntryStateLine $line): EntryState
    {
        $state = new EntryState($user, $entry);
        $state->restoreReadMark(new BackedUpReadMark($line->isHidden, $line->hiddenAt));
        $state->replaceMarks(new EntryMarks(
            $this->resolveMarkDate($line->favoritedAt, $entry),
            $this->resolveMarkDate($line->keptAt, $entry),
            $line->likedAt,
        ));
        if ($line->isViewed) {
            // A "viewed" line without its timestamp keeps the flag and takes the restore's own time.
            $state->markViewed($line->viewedAt ?? $this->clock->now());
        }

        return $state;
    }

    private function resolveMarkDate(?\DateTimeImmutable $markedAt, Entry $entry): ?\DateTimeImmutable
    {
        return null !== $markedAt && EntryStateLine::isUndatedMark($markedAt) ? $entry->getEffectiveDate() : $markedAt;
    }
}
