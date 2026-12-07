<?php

declare(strict_types=1);

namespace App\Service\Library\EntryList;

use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;

final readonly class EntryStates
{
    public function __construct(
        private EntryListRepository $entryList,
        private EntryListRowEnricher $enricher,
    ) {
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<EntryListRow>
     */
    public function findForUser(int $userId, array $entryIds): array
    {
        return $this->enricher->enrichState($this->entryList->findCompletionRowsForUser($userId, $entryIds), $userId);
    }
}
