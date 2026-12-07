<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261207120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261207120000Test extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261207120000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE entry (id INTEGER PRIMARY KEY, parent_id INTEGER DEFAULT NULL)');
        $this->connection->executeStatement('CREATE INDEX idx_entry_parent ON entry (parent_id)');
    }

    public function testUpMakesTheIndexPartialOnSqlite(): void
    {
        $this->migrateUp();

        self::assertSame(
            'CREATE INDEX idx_entry_parent ON entry (parent_id) WHERE parent_id IS NOT NULL',
            $this->readIndexSql(),
        );
    }

    public function testDownMakesItPlainAgain(): void
    {
        $this->migrateUp();

        $migration = $this->buildMigration($this->connection);
        $migration->down(new Schema());
        $this->execute($migration);

        self::assertSame('CREATE INDEX idx_entry_parent ON entry (parent_id)', $this->readIndexSql());
    }

    public function testMySqlKeepsThePlainIndex(): void
    {
        $mySql = DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '8.0.36']);

        $migration = $this->buildMigration($mySql);
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    private function migrateUp(): void
    {
        $migration = $this->buildMigration($this->connection);
        $migration->up(new Schema());
        $this->execute($migration);
    }

    private function buildMigration(Connection $connection): Version20261207120000
    {
        return new Version20261207120000($connection, new NullLogger());
    }

    private function execute(Version20261207120000 $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }

    private function readIndexSql(): mixed
    {
        return $this->connection->fetchOne("SELECT sql FROM sqlite_master WHERE name = 'idx_entry_parent'");
    }
}
