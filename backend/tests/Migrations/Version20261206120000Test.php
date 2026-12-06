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

    public function testDownDropsTheIndex(): void
    {
        $this->migrateUp();

        $migration = $this->buildMigration();
        $migration->down(new Schema());
        $this->execute($migration);

        self::assertFalse($this->connection->createSchemaManager()->introspectTable('entry')->hasIndex('idx_entry_feed_root'));
    }

    private function migrateUp(): void
    {
        $migration = $this->buildMigration();
        $migration->up(new Schema());
        $this->execute($migration);
    }

    private function buildMigration(): Version20261206120000
    {
        return new Version20261206120000($this->connection, new NullLogger());
    }

    private function execute(Version20261206120000 $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }
}
