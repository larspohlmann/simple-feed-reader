<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/** SQLite's sqlite_stat1, sampled at the analysis_limit SqliteConnectionSetupDriver sets; MySQL keeps its own. */
final readonly class PlannerStatisticsRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function refresh(): void
    {
        if (DatabasePlatform::isMySql($this->connection)) {
            return;
        }

        $this->connection->executeStatement('ANALYZE');
    }
}
