<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\UserChanges;

final readonly class ReaderWrites
{
    public const int MAX_PATCHED_STATES = 500;

    public function __construct(
        private UserChanges $userChanges,
        private ListCacheMarks $marks,
        private ListPageRebuilder $rebuilder,
        private DeclaredWrites $declaredWrites,
    ) {
    }

    /**
     * @param list<RecordedEntryStateModel> $states
     */
    public function recordReadStates(int $userId, array $states): void
    {
        if (\count($states) > self::MAX_PATCHED_STATES) {
            $this->recordReaderWide($userId);

            return;
        }
        $this->userChanges->recordEntryStates($userId, $states);
        if (array_any($states, static fn (RecordedEntryStateModel $state): bool => $state->isHidden === false)) {
            $this->marks->markUserDirty($userId);
            $this->declaredWrites->recordStaleViews();
        }
    }

    public function recordReaderWide(int $userId): void
    {
        $this->userChanges->recordReaderWide($userId);
        $this->marks->markUserDirty($userId);
        $this->declaredWrites->recordStaleViews();
    }

    public function deferRebuild(int $userId): void
    {
        $this->marks->markUserDirty($userId);
    }

    public function rebuildUser(int $userId): void
    {
        $this->rebuilder->rebuildUser($userId);
    }

    public function rebuildStaleViews(int $userId): void
    {
        $this->rebuilder->rebuildStaleViews($userId);
    }
}
