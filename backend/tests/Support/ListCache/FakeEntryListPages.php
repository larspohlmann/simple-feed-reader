<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Repository\EntryQuery;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Library\ListCache\Model\ListPageModel;
use App\Service\Library\ListCache\Model\ListPageSource;

/** Builds a page that names its query, or a given page, and can run a write in the middle of the build. */
final class FakeEntryListPages implements EntryListPagesInterface
{
    /** @var list<EntryQuery> */
    public private(set) array $queries = [];

    /** @var ?\Closure(EntryQuery): void */
    private ?\Closure $duringBuild = null;

    private ?string $json = null;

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

    public function willBuild(string $json): void
    {
        $this->json = $json;
    }

    public function buildPage(EntryQuery $query): ListPageModel
    {
        $this->queries[] = $query;
        if ($this->duringBuild !== null) {
            ($this->duringBuild)($query);
        }

        return new ListPageModel($this->json ?? self::formatPage($query), ListPageSource::DatabaseCacheOff);
    }
}
