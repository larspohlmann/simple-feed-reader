<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use Doctrine\DBAL\Connection;

final readonly class BulkInserter
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param list<mixed> $parameters
     */
    public function execute(string $sql, array $parameters = []): void
    {
        $this->connection->executeStatement($sql, $parameters);
    }

    /**
     * @param list<string> $columns
     * @param iterable<list<mixed>> $rows
     */
    public function insertRows(string $table, array $columns, iterable $rows, int $chunkSize = 1000): void
    {
        $chunk = [];
        foreach ($rows as $row) {
            $chunk[] = $row;
            if (\count($chunk) === $chunkSize) {
                $this->insertChunk($table, $columns, $chunk);
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            $this->insertChunk($table, $columns, $chunk);
        }
    }

    /**
     * @param list<string> $columns
     * @param non-empty-list<list<mixed>> $rows
     */
    private function insertChunk(string $table, array $columns, array $rows): void
    {
        $rowPlaceholders = '(' . implode(', ', array_fill(0, \count($columns), '?')) . ')';

        $this->connection->executeStatement(
            \sprintf(
                'INSERT INTO %s (%s) VALUES %s',
                $table,
                implode(', ', $columns),
                implode(', ', array_fill(0, \count($rows), $rowPlaceholders)),
            ),
            array_merge(...$rows),
        );
    }
}
