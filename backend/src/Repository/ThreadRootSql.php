<?php

declare(strict_types=1);

namespace App\Repository;

/** The native-SQL twin of ThreadRootDql, for the DBAL reads. */
final class ThreadRootSql
{
    private function __construct()
    {
    }

    public static function buildRootOnly(string $entryAlias): string
    {
        return $entryAlias . '.parent_id IS NULL';
    }
}
