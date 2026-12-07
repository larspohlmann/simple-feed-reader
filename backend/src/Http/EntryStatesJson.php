<?php

declare(strict_types=1);

namespace App\Http;

use App\Repository\EntryListRow;

/** @phpstan-import-type EntryStateRow from EntryJson */
final readonly class EntryStatesJson
{
    public function __construct(private EntryJson $entryJson)
    {
    }

    /**
     * @param list<EntryListRow> $rows
     *
     * @return array{states: list<EntryStateRow>}
     */
    public function from(array $rows): array
    {
        return ['states' => array_map($this->entryJson->stateRow(...), $rows)];
    }
}
