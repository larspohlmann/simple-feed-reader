<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\EntryParentIndex;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class EntryParentIndexTest extends TestCase
{
    private const string PARTIAL = 'CREATE INDEX idx_entry_parent ON entry (parent_id) WHERE parent_id IS NOT NULL';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE entry (id INTEGER PRIMARY KEY, parent_id INTEGER DEFAULT NULL)',
        );
        $this->connection->executeStatement('CREATE INDEX idx_entry_parent ON entry (parent_id)');
        $this->connection->executeStatement(
            'WITH RECURSIVE counter(value) AS'
            . ' (SELECT 1 UNION ALL SELECT value + 1 FROM counter WHERE value < 2000)'
            . ' INSERT INTO entry (id, parent_id)'
            . ' SELECT value, CASE WHEN value % 40 = 0 THEN value - 1 END FROM counter',
        );
        $this->analyze();
    }

    public function testInstallPartialLeavesOnlyParentedEntriesInTheIndex(): void
    {
        $this->execute(EntryParentIndex::installPartial());

        self::assertSame(self::PARTIAL, $this->readIndexSql());
    }

    public function testThreadRootsArePlannedWithoutTheIndex(): void
    {
        $this->execute(EntryParentIndex::installPartial());
        $this->analyze();

        self::assertStringNotContainsString(
            EntryParentIndex::NAME,
            $this->explain('SELECT id FROM entry WHERE parent_id IS NULL'),
        );
    }

    public function testChildLookupStillUsesTheIndex(): void
    {
        $this->execute(EntryParentIndex::installPartial());
        $this->analyze();

        self::assertStringContainsString(
            EntryParentIndex::NAME,
            $this->explain('SELECT id FROM entry WHERE parent_id = 39'),
        );
    }

    public function testInstallFullRestoresThePlainIndex(): void
    {
        $this->execute(EntryParentIndex::installPartial());
        $this->execute(EntryParentIndex::installFull());

        self::assertSame('CREATE INDEX idx_entry_parent ON entry (parent_id)', $this->readIndexSql());
    }

    /** As the app samples (PlannerStatisticsRepository): at this limit the plain index looks selective for NULL. */
    private function analyze(): void
    {
        $this->connection->executeStatement('PRAGMA analysis_limit = 400');
        $this->connection->executeStatement('ANALYZE');
    }

    /** @param list<string> $statements */
    private function execute(array $statements): void
    {
        foreach ($statements as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    private function readIndexSql(): mixed
    {
        return $this->connection->fetchOne("SELECT sql FROM sqlite_master WHERE name = 'idx_entry_parent'");
    }

    private function explain(string $query): string
    {
        $steps = $this->connection->fetchAllAssociative('EXPLAIN QUERY PLAN ' . $query);

        return implode("\n", array_filter(array_column($steps, 'detail'), is_string(...)));
    }
}
