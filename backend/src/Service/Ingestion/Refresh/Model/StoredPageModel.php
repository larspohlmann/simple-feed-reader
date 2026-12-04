<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh\Model;

use App\Entity\Entry;

final readonly class StoredPageModel
{
    /**
     * @param list<Entry> $createdRoots the created entries that stayed roots
     * @param list<Entry> $linked       the stored entries the page linked under a parent
     */
    public function __construct(public array $createdRoots, public array $linked)
    {
    }

    /** @return list<int> */
    public function linkedIds(): array
    {
        return array_map(static fn (Entry $entry): int => $entry->requireId(), $this->linked);
    }

    /** @return list<string> */
    public function linkedParentGuids(): array
    {
        return array_values(array_filter(
            array_map(static fn (Entry $entry): ?string => $entry->getParent()?->getGuid(), $this->linked),
            static fn (?string $guid): bool => $guid !== null,
        ));
    }
}
