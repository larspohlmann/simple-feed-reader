<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261206160000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261206160000Test extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261206160000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE entry_state (user_id INTEGER NOT NULL, entry_id INTEGER NOT NULL,'
            . ' is_viewed BOOLEAN NOT NULL, viewed_at DATETIME DEFAULT NULL, liked_at DATETIME DEFAULT NULL,'
            . ' PRIMARY KEY (user_id, entry_id))',
        );
        $this->connection->executeStatement(
            'CREATE INDEX idx_entry_state_user_liked_at ON entry_state (user_id, liked_at)',
        );
    }

    public function testUpAddsTheViewedIndexesBesideTheExistingOnes(): void
    {
        $this->migrateUp();

        self::assertSame(['viewed_at'], $this->indexColumns('idx_entry_state_viewed_at'));
        self::assertSame(['user_id', 'is_viewed', 'viewed_at'], $this->indexColumns('idx_entry_state_user_viewed'));
        self::assertSame(['user_id', 'liked_at'], $this->indexColumns('idx_entry_state_user_liked_at'));
    }

    public function testDownDropsOnlyTheViewedIndexes(): void
    {
        $this->migrateUp();
        $this->migrateDown();

        $table = $this->connection->createSchemaManager()->introspectTable('entry_state');
        self::assertFalse($table->hasIndex('idx_entry_state_viewed_at'));
        self::assertFalse($table->hasIndex('idx_entry_state_user_viewed'));
        self::assertTrue($table->hasIndex('idx_entry_state_user_liked_at'));
    }

    /** @return list<string> */
    private function indexColumns(string $index): array
    {
        return $this->connection->createSchemaManager()
            ->introspectTable('entry_state')
            ->getIndex($index)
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

    private function buildMigration(): Version20261206160000
    {
        return new Version20261206160000($this->connection, new NullLogger());
    }

    private function execute(Version20261206160000 $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }
}
