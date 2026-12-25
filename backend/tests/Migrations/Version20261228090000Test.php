<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\SkipMigration;
use DoctrineMigrations\Version20261228090000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261228090000Test extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261228090000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE rule (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, term VARCHAR(100) NOT NULL)',
        );
        $this->connection->executeStatement("INSERT INTO rule (id, term) VALUES (3, 'election')");
    }

    public function testUpLeavesEveryStoredRuleOutsideTheDigest(): void
    {
        $this->migrateUp();

        self::assertEquals(
            [['id' => 3, 'term' => 'election', 'include_in_digest' => 0]],
            $this->readRows(),
        );
    }

    public function testDownDropsTheColumn(): void
    {
        $this->migrateUp();

        $migration = $this->buildMigration();
        $migration->down(new Schema());
        $this->execute($migration);

        self::assertSame([['id' => 3, 'term' => 'election']], $this->readRows());
    }

    public function testDownSkipsWhenNotApplied(): void
    {
        $this->expectException(SkipMigration::class);

        $this->buildMigration()->down(new Schema());
    }

    public function testUpChangesNothingOnASecondRun(): void
    {
        $this->migrateUp();
        $migration = $this->buildMigration();

        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    private function migrateUp(): void
    {
        $migration = $this->buildMigration();
        $migration->up(new Schema());
        $this->execute($migration);
    }

    private function buildMigration(): Version20261228090000
    {
        return new Version20261228090000($this->connection, new NullLogger());
    }

    private function execute(AbstractMigration $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }

    /** @return list<array<string, mixed>> */
    private function readRows(): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM rule ORDER BY id');
    }
}
