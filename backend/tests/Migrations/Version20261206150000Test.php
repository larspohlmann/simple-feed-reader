<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261206150000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261206150000Test extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261206150000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE entry (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, feed_id INTEGER NOT NULL,'
            . ' parent_id INTEGER DEFAULT NULL, created_at DATETIME NOT NULL)',
        );
        $this->connection->executeStatement('CREATE INDEX idx_entry_feed_created ON entry (feed_id, created_at, id)');
        $this->connection->executeStatement(
            'CREATE TRIGGER entry_search_insert AFTER INSERT ON entry BEGIN SELECT 1; END',
        );
    }

    public function testTheIndexCarriesParentIdAfterTheRangeColumns(): void
    {
        $this->migrateUp();

        self::assertSame(['feed_id', 'created_at', 'id', 'parent_id'], $this->indexColumns());
    }

    public function testTheEntryTableKeepsItsTriggers(): void
    {
        $this->migrateUp();

        self::assertSame(
            ['entry_search_insert'],
            $this->connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'trigger'"),
        );
    }

    public function testDownRestoresTheRangeOnlyIndex(): void
    {
        $this->migrateUp();
        $this->migrateDown();

        self::assertSame(['feed_id', 'created_at', 'id'], $this->indexColumns());
    }

    /** @return list<string> */
    private function indexColumns(): array
    {
        return $this->connection->createSchemaManager()
            ->introspectTable('entry')
            ->getIndex('idx_entry_feed_created')
            ->getColumns();
    }

    private function migrateUp(): void
    {
        $migration = $this->buildMigration();
        $migration->up(new Schema());
        $this->execute($migration);
    }

    private function migrateDown(): void
    {
        $migration = $this->buildMigration();
        $migration->down(new Schema());
        $this->execute($migration);
    }

    private function buildMigration(): Version20261206150000
    {
        return new Version20261206150000($this->connection, new NullLogger());
    }

    private function execute(Version20261206150000 $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }
}
