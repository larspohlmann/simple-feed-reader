<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\ORM\QueryBuilder;

/** The one DQL definition of "a thread root": an entry that continues no other. Its native twin is ThreadRootSql. */
final class ThreadRootDql
{
    private function __construct()
    {
    }

    public static function restrict(QueryBuilder $qb, EntryAliases $aliases): void
    {
        $qb->andWhere(self::buildRootOnly($aliases->entry));
    }

    public static function buildRootOnly(string $entryAlias): string
    {
        return $entryAlias . '.parent IS NULL';
    }
}
