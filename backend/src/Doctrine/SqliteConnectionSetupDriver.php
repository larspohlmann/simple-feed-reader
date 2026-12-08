<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Pdo\Sqlite as PdoSqlite;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

final class SqliteConnectionSetupDriver extends AbstractDriverMiddleware
{
    private const array SQLITE_DRIVERS = ['pdo_sqlite', 'sqlite3'];

    /**
     * foreign_keys: SQLite ignores FK constraints, and so every cascade, unless asked. journal_mode=WAL: the default
     * locks readers out for a whole write transaction, and a refresh sweep writes for as long as ingesting takes.
     */
    private const array PRAGMAS = [
        'PRAGMA foreign_keys = ON',
        'PRAGMA journal_mode = WAL',
    ];

    public function __construct(Driver $wrappedDriver, private readonly LoggerInterface $logger)
    {
        parent::__construct($wrappedDriver);
    }

    public function connect(#[SensitiveParameter] array $params): Connection
    {
        $connection = parent::connect($params);

        if (!in_array($params['driver'] ?? null, self::SQLITE_DRIVERS, true)) {
            return $connection;
        }

        foreach (self::PRAGMAS as $pragma) {
            $connection->exec($pragma);
        }
        $this->beginTransactionsImmediately($connection);
        if (!$this->hasStatisticsTable($connection)) {
            $this->gatherFirstPlannerStatistics($connection);
        }
        $this->registerSearchFunctions($connection);

        return $connection;
    }

    /**
     * A deferred transaction that reads before it writes fails at once, past busy_timeout, when another connection
     * commits in between; the worker writes its heartbeat every ten seconds (#2799).
     */
    private function beginTransactionsImmediately(Connection $connection): void
    {
        $nativeConnection = $connection->getNativeConnection();
        if (!$nativeConnection instanceof PdoSqlite) {
            return;
        }
        $nativeConnection->setAttribute(PdoSqlite::ATTR_TRANSACTION_MODE, PdoSqlite::TRANSACTION_MODE_IMMEDIATE);
    }

    private function hasStatisticsTable(Connection $connection): bool
    {
        return $connection->query("SELECT 1 FROM sqlite_master WHERE name = 'sqlite_stat1'")->fetchOne() !== false;
    }

    /**
     * Without sqlite_stat1 the planner guesses, and the Viewed list takes minutes; the daily refresh keeps it fresh
     * from then on. Analyzing needs the write lock, so it never waits for a writer and never fails the open.
     */
    private function gatherFirstPlannerStatistics(Connection $connection): void
    {
        $busyTimeout = filter_var($connection->query('PRAGMA busy_timeout')->fetchOne(), FILTER_VALIDATE_INT);
        $connection->exec('PRAGMA busy_timeout = 0');
        try {
            $connection->exec('PRAGMA analysis_limit = 400');
            $connection->exec('ANALYZE');
        } catch (DriverException $exception) {
            $this->logger->info('SQLite planner statistics not gathered', ['exception' => $exception]);
        } finally {
            $connection->exec(sprintf('PRAGMA busy_timeout = %d', $busyTimeout));
        }
    }


    /**
     * NORMALIZE_WORD_BOUNDARIES is one native call because the nested-REPLACE rendering overflows the parser stack of
     * SQLite before 3.46 (#584). It folds too, so a whole-word check costs one call on each index candidate.
     */
    private function registerSearchFunctions(Connection $connection): void
    {
        $nativeConnection = $connection->getNativeConnection();
        if (!$nativeConnection instanceof PdoSqlite) {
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
