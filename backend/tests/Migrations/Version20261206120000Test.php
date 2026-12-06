<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261206120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261206120000Test extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261206120000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE entry (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, feed_id INTEGER NOT NULL,'
            . ' parent_id INTEGER DEFAULT NULL, effective_date DATETIME NOT NULL, canonical_item_id INTEGER DEFAULT NULL)',
        );
    }

    public function testItIndexesEveryEntryOfAFeedWithTheColumnsTheCountsRead(): void
    {
        $this->migrateUp();

        $index = $this->connection->createSchemaManager()->introspectTable('entry')->getIndex('idx_entry_feed_root');

        self::assertSame(['feed_id', 'parent_id', 'effective_date', 'canonical_item_id'], $index->getColumns());
    }

    public function testALaterMigrationFindsNothingToRebuild(): void
    {
        $this->migrateUp();

        $schemaManager = $this->connection->createSchemaManager();
        $migrated = $schemaManager->introspectSchema();
        $diff = $schemaManager->createComparator()->compareSchemas($migrated, clone $migrated);

        self::assertSame([], $this->connection->getDatabasePlatform()->getAlterSchemaSQL($diff));
    }

    public function testDownDropsTheIndex(): void
    {
        $this->migrateUp();

        $migration = new Version20261206120000($this->connection, new NullLogger());
        $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }

        self::assertFalse($this->connection->createSchemaManager()->introspectTable('entry')->hasIndex('idx_entry_feed_root'));
    }

    private function migrateUp(): void
    {
        $migration = new Version20261206120000($this->connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }
}
