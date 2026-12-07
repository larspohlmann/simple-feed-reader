<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Repository\EntryQuery;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;

/** Builds a page that names its query, and can run a write in the middle of the build. */
final class FakeEntryListPages implements EntryListPagesInterface
{
    /** @var list<EntryQuery> */
    public private(set) array $queries = [];

    /** @var ?\Closure(EntryQuery): void */
    private ?\Closure $duringBuild = null;

    public static function formatPage(EntryQuery $query): string
    {
        return sprintf(
            '{"user":%d,"view":"%s","order":"%s"}',
            $query->userId,
            $query->view->value,
            $query->order->value,
        );
    }

    /**
     * @param \Closure(EntryQuery): void $write
     */
    public function writeDuringBuild(\Closure $write): void
    {
        $this->duringBuild = $write;
    }

    public function buildPageJson(EntryQuery $query): string
    {
        $this->queries[] = $query;
        if ($this->duringBuild !== null) {
            ($this->duringBuild)($query);
        }

        return self::formatPage($query);
    }
}
