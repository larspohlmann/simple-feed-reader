<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

final readonly class PlannerStatisticsRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function isKeptByTheDatabase(): bool
    {
        return DatabasePlatform::isMySql($this->connection);
    }

    public function refresh(): void
    {
        if ($this->isKeptByTheDatabase()) {
            return;
        }

        $this->connection->executeStatement('PRAGMA analysis_limit = 400');
        $this->connection->executeStatement('ANALYZE');
    }
}
