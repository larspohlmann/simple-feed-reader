<?php

declare(strict_types=1);

namespace App\Service\Foundation\UserChanges;

use App\Repository\UserChangeRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\Model\UserChangeLogModel;

final readonly class UserChanges
{
    public const int RETENTION_SECONDS = 1382400;

    public function __construct(
        private UserChangeRepository $changes,
        private NaiveUtcClock $clock,
    ) {
    }

    /** @param list<RecordedEntryStateModel> $states */
    public function recordEntryStates(int $userId, array $states): void
    {
        if ($states === []) {
            return;
        }

        $this->changes->insertEntryStates($userId, $states, $this->clock->now());
    }

    public function recordUnclassified(int $userId): void
    {
        $this->changes->insertUnclassified($userId, $this->clock->now());
    }

    public function findLatestId(int $userId): int
    {
        return $this->changes->findLatestId($userId);
    }

    public function findSince(int $userId, int $afterId): UserChangeLogModel
    {
        return new UserChangeLogModel($this->changes->findSince($userId, $afterId));
    }

    public function pruneExpired(): int
    {
        return $this->pruneOlderThan($this->clock->now()->modify(\sprintf('-%d seconds', self::RETENTION_SECONDS)));
    }

    public function pruneOlderThan(\DateTimeImmutable $cutoff): int
    {
        return $this->changes->deleteOlderThan($cutoff);
    }
}
