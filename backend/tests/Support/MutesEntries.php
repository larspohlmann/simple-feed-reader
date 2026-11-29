<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\MutedEntry;
use App\Entity\MutedTerm;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Support\MutedTermText;

trait MutesEntries
{
    private function persistMutedTerm(User $user, MutedTermKind $kind, string $term): MutedTerm
    {
        $mutedTerm = new MutedTerm(
            $user,
            $kind,
            $term,
            MutedTermText::requireNormalized($kind, $term),
            new \DateTimeImmutable('2026-11-29 12:00:00'),
        );
        $this->entityManager->persist($mutedTerm);
        $this->entityManager->flush();

        return $mutedTerm;
    }

    private function muteEntry(User $user, Entry $entry, MutedTerm $term): void
    {
        $mutedAt = new \DateTimeImmutable('2026-11-29 12:00:00');
        $this->entityManager->persist(new MutedEntry($user, $entry, $term, $mutedAt));
        $this->entityManager->flush();
    }
}
