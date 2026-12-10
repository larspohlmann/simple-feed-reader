<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\User;

trait HoldsEntriesInSavedSearches
{
    /** @var array<int, SavedSearch> */
    private array $savedSearchesByUser = [];

    private function holdInSavedSearch(User $user, Entry $entry): void
    {
        $userId = $user->requireId();
        if (!isset($this->savedSearchesByUser[$userId])) {
            $this->savedSearchesByUser[$userId] = new SavedSearch($user, 'term', false);
            $this->entityManager->persist($this->savedSearchesByUser[$userId]);
        }
        $this->entityManager->persist(new SavedSearchEntry(
            $this->savedSearchesByUser[$userId],
            $entry,
            new \DateTimeImmutable('2026-12-10 09:00:00'),
        ));
        $this->entityManager->flush();
    }
}
