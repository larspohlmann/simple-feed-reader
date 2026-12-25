<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\SkipMigration;
use DoctrineMigrations\Version20261227120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261227120000Test extends TestCase
{
    private const int READ_LATER = 1;

    private const int WORK = 2;

    private const int LOWER_RULE = 3;

    private const int HIGHER_RULE = 4;

    private const int MUTE_RULE = 5;

    private const int WORK_RULE = 6;

    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261227120000.php';
        $this->connection = $this->openSeededDatabase();
    }

    public function testUpKeepsEachRuleLabel(): void
    {
        $this->migrateUp($this->connection);

        self::assertSame(
            [[self::LOWER_RULE, 25], [self::WORK_RULE, 26]],
            $this->readRuleRows($this->connection),
        );
        self::assertSame(
            [self::READ_LATER, 25, '2026-12-01 11:00:00', 0],
            $this->connection->fetchNumeric(
                'SELECT label_id, entry_id, labeled_at, by_hand FROM entry_label WHERE label_id = 1 AND entry_id = 25',
            ),
        );
    }

    public function testUpLeavesHandLabelsWithoutARule(): void
    {
        $this->migrateUp($this->connection);

        self::assertSame(
            [[self::READ_LATER, 21, '2026-12-01 10:00:00', 1], [self::WORK, 25, '2026-12-01 12:00:00', 1]],
            $this->connection->fetchAllNumeric(
                'SELECT label_id, entry_id, labeled_at, by_hand FROM entry_label WHERE by_hand = 1 ORDER BY 1, 2',
            ),
        );
        self::assertSame(
            [],
            $this->connection->fetchFirstColumn('SELECT rule_id FROM entry_label_rule WHERE entry_id = 21'),
        );
    }

    public function testUpLetsLabelRulesMatchAgain(): void
    {
        $this->migrateUp($this->connection);

        self::assertSame(
            [
                [self::LOWER_RULE, 0, 2147483647],
                [self::HIGHER_RULE, 0, 2147483647],
                [self::MUTE_RULE, 26, 26],
                [self::WORK_RULE, 0, 2147483647],
            ],
            $this->readBackfills($this->connection),
        );
    }

    public function testDeletingARuleOrAnEntryDeletesItsRuleRows(): void
    {
        $this->migrateUp($this->connection);
        $this->insertRuleRow(self::HIGHER_RULE, 25);

        $this->connection->delete('rule', ['id' => self::LOWER_RULE]);
        $this->connection->delete('entry', ['id' => 26]);

        self::assertSame([[self::HIGHER_RULE, 25]], $this->readRuleRows($this->connection));
    }

    public function testDownNamesTheLowestRule(): void
    {
        $this->migrateUp($this->connection);
        $this->insertRuleRow(self::HIGHER_RULE, 25);
        $this->insertRuleRow(self::HIGHER_RULE, 21);

        $this->migrateDown();

        self::assertSame(
            [
                [self::READ_LATER, 21, null, 1],
                [self::READ_LATER, 25, self::LOWER_RULE, 0],
                [self::WORK, 25, null, 1],
                [self::WORK, 26, self::WORK_RULE, 0],
            ],
            $this->connection->fetchAllNumeric(
                'SELECT label_id, entry_id, rule_id, by_hand FROM entry_label ORDER BY 1, 2',
            ),
        );
    }

    public function testDownRestoresTheIndexesAndDropsTheTable(): void
    {
        $before = $this->readIndexesAndTables();
        $this->migrateUp($this->connection);

        $this->migrateDown();

        self::assertSame($before, $this->readIndexesAndTables());
    }

    public function testUpRunsNothingWhenAlreadyApplied(): void
    {
        $this->migrateUp($this->connection);

        $repeated = $this->buildMigration($this->connection);
        $repeated->up(new Schema());

        self::assertSame([], $repeated->getSql());
    }

    public function testUpCreatesTheTableAfterADownOfTheEarlierMigrationThatBrokeOff(): void
    {
        $this->migrateUp($this->connection);
        $ruleTable = $this->readIndexesAndTables();
        $this->migrateDown();
        $this->connection->executeStatement('DROP INDEX idx_entry_label_rule');
        $this->connection->executeStatement('ALTER TABLE entry_label DROP COLUMN rule_id');

        $this->migrateUp($this->connection);

        self::assertSame($ruleTable, $this->readIndexesAndTables());
        self::assertSame([], $this->readRuleRows($this->connection));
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
        self::assertGreaterThan(4, $statementCount);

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
            [[self::LOWER_RULE, 25], [self::WORK_RULE, 26]],
            $this->readRuleRows($connection),
        );
        self::assertSame(
            [
                ['label_id' => self::READ_LATER, 'entry_id' => 21, 'labeled_at' => '2026-12-01 10:00:00', 'by_hand' => 1],
                ['label_id' => self::READ_LATER, 'entry_id' => 25, 'labeled_at' => '2026-12-01 11:00:00', 'by_hand' => 0],
                ['label_id' => self::WORK, 'entry_id' => 25, 'labeled_at' => '2026-12-01 12:00:00', 'by_hand' => 1],
                ['label_id' => self::WORK, 'entry_id' => 26, 'labeled_at' => '2026-12-01 13:00:00', 'by_hand' => 0],
            ],
            $connection->fetchAllAssociative('SELECT * FROM entry_label ORDER BY label_id, entry_id'),
        );
        self::assertSame([self::MUTE_RULE, 26, 26], $this->readBackfills($connection)[2]);
        self::assertSame(
            [
                'IDX_124A7032744E0351' => 'CREATE INDEX IDX_124A7032744E0351 ON entry_label_rule (rule_id)',
                'idx_entry_label_rule_entry' => 'CREATE INDEX idx_entry_label_rule_entry ON entry_label_rule (entry_id)',
            ],
            $connection->fetchAllKeyValue(
                "SELECT name, sql FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL ORDER BY name",
            ),
        );
    }

    private function openSeededDatabase(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (
            [
                'PRAGMA foreign_keys = ON',
                'CREATE TABLE entry (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL)',
                'CREATE TABLE label (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL)',
                'CREATE TABLE rule (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, action VARCHAR(16) NOT NULL,'
                    . ' label_id INTEGER DEFAULT NULL, matched_up_to_entry_id INTEGER DEFAULT 0 NOT NULL,'
                    . ' backfill_ceiling_entry_id INTEGER DEFAULT 0 NOT NULL)',
                'CREATE TABLE entry_label (label_id INTEGER NOT NULL, entry_id INTEGER NOT NULL,'
                    . ' labeled_at DATETIME NOT NULL, rule_id INTEGER DEFAULT NULL CONSTRAINT FK_8ABD334E744E0351'
                    . ' REFERENCES rule (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE,'
                    . ' by_hand BOOLEAN DEFAULT 1 NOT NULL, PRIMARY KEY (label_id, entry_id),'
                    . ' CONSTRAINT FK_8ABD334E33B92F39 FOREIGN KEY (label_id) REFERENCES label (id) ON DELETE CASCADE,'
                    . ' CONSTRAINT FK_8ABD334EBA364942 FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE)',
                'CREATE INDEX idx_entry_label_rule ON entry_label (rule_id) WHERE rule_id IS NOT NULL',
                'INSERT INTO entry (id) VALUES (21), (25), (26)',
                'INSERT INTO label (id) VALUES (1), (2)',
                'INSERT INTO rule (id, action, label_id, matched_up_to_entry_id, backfill_ceiling_entry_id) VALUES'
                    . " (3, 'label', 1, 26, 26), (4, 'label', 1, 20, 26), (5, 'mute', NULL, 26, 26),"
                    . " (6, 'label', 2, 26, 26)",
                'INSERT INTO entry_label (label_id, entry_id, labeled_at, rule_id, by_hand) VALUES'
                    . " (1, 21, '2026-12-01 10:00:00', NULL, 1), (1, 25, '2026-12-01 11:00:00', 3, 0),"
                    . " (2, 25, '2026-12-01 12:00:00', NULL, 1), (2, 26, '2026-12-01 13:00:00', 6, 0)",
            ] as $statement
        ) {
            $connection->executeStatement($statement);
        }

        return $connection;
    }

    private function insertRuleRow(int $ruleId, int $entryId): void
    {
        $this->connection->insert('entry_label_rule', ['rule_id' => $ruleId, 'entry_id' => $entryId]);
    }

    /** @return list<list<mixed>> */
    private function readRuleRows(Connection $connection): array
    {
        return $connection->fetchAllNumeric('SELECT rule_id, entry_id FROM entry_label_rule ORDER BY 1, 2');
    }

    /** @return list<list<mixed>> */
    private function readBackfills(Connection $connection): array
    {
        return $connection->fetchAllNumeric(
            'SELECT id, matched_up_to_entry_id, backfill_ceiling_entry_id FROM rule ORDER BY id',
        );
    }

    /** @return array<mixed> the indexes with their definition, then the tables */
    private function readIndexesAndTables(): array
    {
        return $this->connection->fetchAllKeyValue(
            "SELECT name, CASE type WHEN 'index' THEN sql END FROM sqlite_master"
            . " WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name",
        );
    }

    private function migrateUp(Connection $connection): void
    {
        $migration = $this->buildMigration($connection);
        $migration->up(new Schema());
        $this->execute($connection, $migration);
    }

    private function migrateDown(): void
    {
        $migration = $this->buildMigration($this->connection);
        $migration->down(new Schema());
        $this->execute($this->connection, $migration);
    }

    private function buildMigration(Connection $connection): Version20261227120000
    {
        return new Version20261227120000($connection, new NullLogger());
    }

    private function execute(Connection $connection, Version20261227120000 $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
