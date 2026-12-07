<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Repository\EntryQuery;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;

/** The cache's database builder in the test container, so a test can tell a patched page from a rebuilt one. */
final class CountingEntryListPages implements EntryListPagesInterface
{
    public private(set) int $builds = 0;

    public function __construct(private readonly EntryListPagesInterface $inner)
    {
    }

    public function buildPageJson(EntryQuery $query): string
    {
        ++$this->builds;

        return $this->inner->buildPageJson($query);
    }
}
