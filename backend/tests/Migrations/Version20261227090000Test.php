<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\SkipMigration;
use DoctrineMigrations\Version20261227090000;
use DoctrineMigrations\Version20261227120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261227090000Test extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261227090000.php';
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261227120000.php';
        $this->connection = $this->openSeededDatabase();
    }

    public function testUpMarksOnlyRuleLabelsAsNotByHand(): void
    {
        $this->migrateUp($this->connection);

        $this->assertMigrated($this->connection);
    }

    public function testALabelStoredWithoutTheFlagIsByHand(): void
    {
        $this->migrateUp($this->connection);

        $this->connection->insert('entry_label', [
            'label_id' => 6,
            'entry_id' => 22,
            'labeled_at' => '2026-12-02 10:00:00',
        ]);

        self::assertEquals(
            1,
            $this->connection->fetchOne('SELECT by_hand FROM entry_label WHERE label_id = 6 AND entry_id = 22'),
        );
    }

    public function testDownDropsTheColumn(): void
    {
        $schemaBefore = $this->readSchema();
        $rowsBefore = $this->readRows();
        $this->migrateUp($this->connection);

        $migration = $this->buildMigration($this->connection);
        $migration->down(new Schema());
        $this->execute($this->connection, $migration);

        self::assertSame($schemaBefore, $this->readSchema());
        self::assertSame($rowsBefore, $this->readRows());
    }

    public function testUpChangesNothingOnceTheLaterMigrationDroppedTheRuleColumn(): void
    {
        $this->migrateUp($this->connection);
        $later = new Version20261227120000($this->connection, new NullLogger());
        $later->up(new Schema());
        $this->execute($this->connection, $later);
        $schemaBefore = $this->readSchema();
        $rowsBefore = $this->readRows();

        $this->migrateUp($this->connection);

        self::assertSame($schemaBefore, $this->readSchema());
        self::assertSame($rowsBefore, $this->readRows());
    }

    public function testDownSkipsWhenNotApplied(): void
    {
        $this->expectException(SkipMigration::class);

        $this->buildMigration($this->connection)->down(new Schema());
    }

    public function testUpFinishesARunBrokenOffAfterAnyStatement(): void
    {
        $planned = $this->buildMigration($this->connection);
        $planned->up(new Schema());
        $statementCount = \count($planned->getSql());
        self::assertSame(2, $statementCount);

        for ($done = 1; $done <= $statementCount; $done++) {
            $connection = $this->openSeededDatabase();
            $broken = $this->buildMigration($connection);
            $broken->up(new Schema());
            foreach (\array_slice($broken->getSql(), 0, $done) as $query) {
                $connection->executeStatement($query->getStatement());
            }

            $this->migrateUp($connection);

            $this->assertMigrated($connection);
        }
    }

    private function assertMigrated(Connection $connection): void
    {
        self::assertSame(
            [
                [5, 21, '2026-12-01 10:00:00', null, 1],
                [5, 22, '2026-12-01 11:00:00', 3, 0],
                [6, 21, '2026-12-01 12:00:00', null, 1],
            ],
            $connection->fetchAllNumeric(
                'SELECT label_id, entry_id, labeled_at, rule_id, by_hand FROM entry_label ORDER BY 1, 2',
            ),
        );
    }

    private function openSeededDatabase(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (
            [
                'CREATE TABLE entry_label (label_id INTEGER NOT NULL, entry_id INTEGER NOT NULL,'
                    . ' labeled_at DATETIME NOT NULL, rule_id INTEGER DEFAULT NULL, PRIMARY KEY (label_id, entry_id))',
                'CREATE INDEX idx_entry_label_rule ON entry_label (rule_id) WHERE rule_id IS NOT NULL',
                'CREATE TABLE rule (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, action VARCHAR(16) NOT NULL,'
                    . ' matched_up_to_entry_id INTEGER DEFAULT 0 NOT NULL,'
                    . ' backfill_ceiling_entry_id INTEGER DEFAULT 0 NOT NULL)',
                'INSERT INTO entry_label (label_id, entry_id, labeled_at, rule_id) VALUES'
                    . " (5, 21, '2026-12-01 10:00:00', NULL), (5, 22, '2026-12-01 11:00:00', 3),"
                    . " (6, 21, '2026-12-01 12:00:00', NULL)",
            ] as $statement
        ) {
            $connection->executeStatement($statement);
        }

        return $connection;
    }

    private function migrateUp(Connection $connection): void
    {
        $migration = $this->buildMigration($connection);
        $migration->up(new Schema());
        $this->execute($connection, $migration);
    }

    private function buildMigration(Connection $connection): Version20261227090000
    {
        return new Version20261227090000($connection, new NullLogger());
    }

    private function execute(Connection $connection, AbstractMigration $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }

    /** @return array<mixed> definition by table or index name */
    private function readSchema(): array
    {
        return $this->connection->fetchAllKeyValue(
            'SELECT name, sql FROM sqlite_master WHERE sql IS NOT NULL ORDER BY name',
        );
    }

    /** @return list<array<string, mixed>> */
    private function readRows(): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM entry_label ORDER BY 1, 2');
    }
}
