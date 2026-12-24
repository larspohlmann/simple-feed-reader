<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

/** The MySQL/SQLite dialect switch shared by every repository that upserts with a database-specific clause. */
final readonly class DatabasePlatform
{
    public static function isMySql(Connection $connection): bool
    {
        return $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    /** The keyword that turns an INSERT into one that skips rows already stored. */
    public static function insertIgnoreClause(Connection $connection): string
    {
        return self::isMySql($connection) ? 'IGNORE' : 'OR IGNORE';
    }

    /**
     * The clause that makes an INSERT overwrite the listed columns of a row that already holds the same key.
     *
     * @param non-empty-list<string> $conflictColumns the columns of the unique key
     * @param non-empty-list<string> $updateColumns   the columns the incoming row overwrites
     */
    public static function buildUpsertClause(
        Connection $connection,
        array $conflictColumns,
        array $updateColumns,
    ): string {
        return self::buildConflictClause($connection, $conflictColumns) . ' ' . implode(', ', array_map(
            static fn (string $column): string => $column . ' = ' . self::buildIncomingValue($connection, $column),
            $updateColumns,
        ));
    }

    /**
     * The start of an upsert clause, for assignments of the caller's own. MySQL runs those from left to right, each
     * seeing the ones before it; SQLite runs them all on the stored row.
     *
     * @param non-empty-list<string> $conflictColumns the columns of the unique key
     */
    public static function buildConflictClause(Connection $connection, array $conflictColumns): string
    {
        return self::isMySql($connection)
            ? 'ON DUPLICATE KEY UPDATE'
            : 'ON CONFLICT (' . implode(', ', $conflictColumns) . ') DO UPDATE SET';
    }

    /** What the refused row holds in the column, inside an upsert clause. */
    public static function buildIncomingValue(Connection $connection, string $column): string
    {
        return sprintf(self::isMySql($connection) ? 'VALUES(%s)' : 'excluded.%s', $column);
    }
}
