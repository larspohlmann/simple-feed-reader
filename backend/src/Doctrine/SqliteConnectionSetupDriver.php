<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use SensitiveParameter;

final class SqliteConnectionSetupDriver extends AbstractDriverMiddleware
{
    private const array SQLITE_DRIVERS = ['pdo_sqlite', 'sqlite3'];

    /**
     * foreign_keys: SQLite ignores FK constraints, and so every cascade, unless asked. journal_mode=WAL: the default
     * locks readers out for a whole write transaction, and a refresh sweep writes for as long as ingesting takes.
     * optimize: without sqlite_stat1 the planner guesses, and the Viewed list takes minutes; 0x10002 analyzes every
     * table whose statistics are missing or stale, sampling at most analysis_limit rows per index.
     */
    private const array PRAGMAS = [
        'PRAGMA foreign_keys = ON',
        'PRAGMA journal_mode = WAL',
        'PRAGMA analysis_limit = 400',
        'PRAGMA optimize = 0x10002',
    ];

    public function connect(#[SensitiveParameter] array $params): Connection
    {
        $connection = parent::connect($params);

        if (!in_array($params['driver'] ?? null, self::SQLITE_DRIVERS, true)) {
            return $connection;
        }

        foreach (self::PRAGMAS as $pragma) {
            $connection->exec($pragma);
        }
        $this->ensurePlannerStatistics($connection);
        $this->registerSearchFunctions($connection);

        return $connection;
    }

    /** Before 3.46 `PRAGMA optimize` analyzes only tables this connection has queried, so none at open. */
    private function ensurePlannerStatistics(Connection $connection): void
    {
        $statisticsTable = $connection->query("SELECT 1 FROM sqlite_master WHERE name = 'sqlite_stat1'")->fetchOne();
        if ($statisticsTable === false) {
            $connection->exec('ANALYZE');
        }
    }

    /**
     * NORMALIZE_WORD_BOUNDARIES is one native call because the nested-REPLACE rendering overflows the parser stack of
     * SQLite before 3.46 (#584). It folds too, so a whole-word check costs one call on each index candidate.
     */
    private function registerSearchFunctions(Connection $connection): void
    {
        $nativeConnection = $connection->getNativeConnection();
        if (!$nativeConnection instanceof \Pdo\Sqlite) {
            return;
        }

        $functions = [
            NormalizeWordBoundariesFunction::NAME => static fn (string $value): string => SearchFolding::fold(
                WordBoundaries::normalize($value),
            ),
            SearchFoldFunction::NAME => SearchFolding::fold(...),
        ];
        foreach ($functions as $name => $function) {
            $nativeConnection->createFunction(
                $name,
                static fn (?string $value): ?string => $value === null ? null : $function($value),
                1,
            );
        }
    }
}
