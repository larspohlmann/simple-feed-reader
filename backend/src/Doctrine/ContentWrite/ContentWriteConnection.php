<?php

declare(strict_types=1);

namespace App\Doctrine\ContentWrite;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Statement;

/**
 * DBAL's wrapper calls these transaction methods for the outermost transaction only; a nested one is a savepoint,
 * so its writes are held until the real commit.
 */
final class ContentWriteConnection extends AbstractConnectionMiddleware
{
    /** @var array<string, true>|null the tables the open transaction wrote, null outside a transaction */
    private ?array $transactionTables = null;

    public function __construct(Connection $wrappedConnection, private readonly ContentWriteObserverInterface $observer)
    {
        parent::__construct($wrappedConnection);
    }

    public function prepare(string $sql): Statement
    {
        $statement = parent::prepare($sql);
        $tables = WrittenTables::fromSql($sql);

        return $tables === [] ? $statement : new ContentWriteStatement($statement, $this, $tables);
    }

    public function exec(string $sql): int|string
    {
        $affectedRows = parent::exec($sql);
        if ((int) $affectedRows > 0) {
            $this->recordWrites(WrittenTables::fromSql($sql));
        }

        return $affectedRows;
    }

    public function beginTransaction(): void
    {
        parent::beginTransaction();
        $this->transactionTables = [];
    }

    public function commit(): void
    {
        $tables = array_keys($this->transactionTables ?? []);
        $this->transactionTables = null;
        parent::commit();
        if ($tables !== []) {
            $this->observer->recordWrites($tables);
        }
    }

    public function rollBack(): void
    {
        $this->transactionTables = null;
        parent::rollBack();
    }

    /** @param list<string> $tables */
    public function recordWrites(array $tables): void
    {
        if ($tables === []) {
            return;
        }
        if ($this->transactionTables === null) {
            $this->observer->recordWrites($tables);

            return;
        }
        foreach ($tables as $table) {
            $this->transactionTables[$table] = true;
        }
    }
}
