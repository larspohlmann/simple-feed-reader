<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\ORM\QueryBuilder;

/** The columns that mark entry `e` as a copy of another: its id, url, canonical item and that item's cross-post. */
final class CollapseKeyDql
{
    private function __construct()
    {
    }

    /** Replaces the select with the keys and joins the canonical item as `item`; `e` must already be in the query. */
    public static function project(QueryBuilder $qb): QueryBuilder
    {
        return $qb
            ->select('e.id AS id', 'e.location.urlHash AS urlHash', 'IDENTITY(e.canonicalItem) AS itemId')
            ->addSelect('item.crossPostHash AS crossPostHash')
            ->leftJoin('e.canonicalItem', 'item');
    }
}
