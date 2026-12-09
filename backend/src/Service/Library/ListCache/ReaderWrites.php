<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\UserChanges;

final readonly class ReaderWrites
{
    public function __construct(
        private UserChanges $userChanges,
        private ListCacheMarks $marks,
        private ListOpens $opens,
        private ListPageRebuilder $rebuilder,
        private ListPageStore $pages,
    ) {
    }

    /**
     * @param list<RecordedEntryStateModel> $states
     */
    public function recordReadStates(int $userId, array $states): void
    {
        $this->userChanges->recordEntryStates($userId, $states);
    }

    public function recordOtherWrite(int $userId): void
    {
        $this->userChanges->recordUnclassified($userId);
        $this->marks->markUserDirty($userId);
    }

    public function deferRebuild(int $userId): void
    {
        $this->marks->markUserDirty($userId);
    }

    public function rebuildUser(int $userId): void
    {
        if (!$this->pages->isAvailable()) {
            return;
        }

        $this->rebuilder->rebuildUser($userId);
    }

    public function forgetUser(int $userId): void
    {
        $this->opens->forgetUser($userId);
    }
}
