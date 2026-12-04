<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DoctrineMigrations\Version20261204120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261204120000Test extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261204120000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE shared_link (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL)');
        $this->connection->executeStatement(
            'CREATE TABLE entry (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,'
            . ' quoted_shared_link_id INTEGER DEFAULT NULL REFERENCES shared_link (id))',
        );
    }

    public function testALaterMigrationFindsNothingToRebuild(): void
    {
        $migration = new Version20261204120000($this->connection, new NullLogger());
        $schemaManager = $this->connection->createSchemaManager();
        $migration->up($schemaManager->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }

        $migrated = $schemaManager->introspectSchema();
        $diff = $schemaManager->createComparator()->compareSchemas($migrated, clone $migrated);

        self::assertSame([], $this->connection->getDatabasePlatform()->getAlterSchemaSQL($diff));
    }
}
