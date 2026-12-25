<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\SkipMigration;
use DoctrineMigrations\Version20261225090000;
use DoctrineMigrations\Version20261227090000;
use DoctrineMigrations\Version20261227120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261225090000Test extends TestCase
{
    private const int READ_LATER = 5;

    private const int WORK = 6;

    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        foreach (['20261225090000', '20261227090000', '20261227120000'] as $version) {
            require_once \dirname(__DIR__, 2) . '/migrations/Version' . $version . '.php';
        }
        $this->connection = $this->openSeededDatabase();
    }

    public function testUpKeepsEveryLabelAsOneSetByHand(): void
    {
        $this->migrateUp($this->connection);

        $this->assertMigrated($this->connection);
    }

    public function testUpRefusesASecondMuteRuleForTheSameCondition(): void
    {
        $this->migrateUp($this->connection);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->connection->executeStatement(
            'INSERT INTO rule (user_id, action, kind, term, normalized_term, created_at)'
            . " VALUES (1, 'mute', 'words', 'BAYERN', 'bayern', '2026-12-02 10:00:00')",
        );
    }

    public function testUpAcceptsTheSameConditionForAnotherLabel(): void
    {
        $this->migrateUp($this->connection);

        $this->insertLabelRule(8, self::READ_LATER);
        $this->insertLabelRule(9, self::WORK);

        self::assertSame(
            [0, self::READ_LATER, self::WORK],
            $this->connection->fetchFirstColumn(
                "SELECT action_target_id FROM rule WHERE user_id = 1 AND normalized_term = 'bayern' ORDER BY id",
            ),
        );
    }

    public function testDeletingARuleDeletesOnlyTheLabelsItSet(): void
    {
        $this->migrateUp($this->connection);
        $this->insertLabelRule(8, self::READ_LATER);
        $this->insertRuleLabel(8, self::READ_LATER, 23);

        $this->connection->delete('rule', ['id' => 8]);

        self::assertSame(
            [[self::READ_LATER, 21], [self::READ_LATER, 22], [self::WORK, 21]],
            $this->connection->fetchAllNumeric('SELECT label_id, entry_id FROM entry_label ORDER BY 1, 2'),
        );
    }

    public function testDeletingALabelDeletesItsRulesAndRemovalMarks(): void
    {
        $this->migrateUp($this->connection);
        $this->insertLabelRule(8, self::READ_LATER);
        $this->connection->insert('entry_label_removal', ['label_id' => self::READ_LATER, 'entry_id' => 23]);
        $this->connection->insert('entry_label_removal', ['label_id' => self::WORK, 'entry_id' => 23]);

        $this->connection->delete('label', ['id' => self::READ_LATER]);

        self::assertSame([3], $this->connection->fetchFirstColumn('SELECT id FROM rule'));
        self::assertSame([self::WORK], $this->connection->fetchFirstColumn('SELECT label_id FROM entry_label_removal'));
    }

    public function testDownRestoresTheOldTables(): void
    {
        $schemaBefore = $this->readSchema();
        $rowsBefore = $this->readOldRows();
        $this->migrateUp($this->connection);

        $this->migrateDown();

        self::assertSame($schemaBefore, $this->readSchema());
        self::assertSame($rowsBefore, $this->readOldRows());
    }

    public function testDownDropsWhatTheOldTablesCannotTellApart(): void
    {
        $rowsBefore = $this->readOldRows();
        $this->migrateUp($this->connection);
        $this->insertLabelRule(8, self::READ_LATER);
        $this->insertLabelRule(9, self::WORK);
        $this->insertRuleLabel(8, self::READ_LATER, 23);

        $this->migrateDown();

        self::assertSame($rowsBefore, $this->readOldRows());
    }

    public function testUpRunsNothingWhenAlreadyApplied(): void
    {
        $this->migrateUp($this->connection);

        $this->assertNothingLeftToDo();
    }

    public function testUpDoesNotBringBackTheRuleColumnALaterMigrationDropped(): void
    {
        $this->migrateUp($this->connection);
        foreach (
            [
                new Version20261227090000($this->connection, new NullLogger()),
                new Version20261227120000($this->connection, new NullLogger()),
            ] as $later
        ) {
            $later->up(new Schema());
            $this->execute($this->connection, $later);
        }

        $this->assertNothingLeftToDo();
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

    private function assertNothingLeftToDo(): void
    {
        $repeated = $this->buildMigration($this->connection);
        $repeated->up(new Schema());

        self::assertSame([], $repeated->getSql());
    }

    private function assertMigrated(Connection $connection): void
    {
        self::assertSame(
            [[3, 'mute', null, 0, 'words', 'Bayern', 'bayern']],
            $connection->fetchAllNumeric(
                'SELECT id, action, label_id, action_target_id, kind, term, normalized_term FROM rule',
            ),
        );
        self::assertSame(
            [
                [self::READ_LATER, 21, '2026-12-01 10:00:00', null],
                [self::READ_LATER, 22, '2026-12-01 11:00:00', null],
                [self::WORK, 21, '2026-12-01 12:00:00', null],
            ],
            $connection->fetchAllNumeric('SELECT label_id, entry_id, labeled_at, rule_id FROM entry_label ORDER BY 1, 2'),
        );
        self::assertSame(
            [
                'IDX_580D91BE33B92F39' => 'CREATE INDEX IDX_580D91BE33B92F39 ON entry_label_removal (label_id)',
                'IDX_8ABD334E33B92F39' => 'CREATE INDEX IDX_8ABD334E33B92F39 ON entry_label (label_id)',
                'idx_entry_label_entry' => 'CREATE INDEX idx_entry_label_entry ON entry_label (entry_id)',
                'idx_entry_label_removal_entry'
                    => 'CREATE INDEX idx_entry_label_removal_entry ON entry_label_removal (entry_id)',
                'idx_entry_label_rule'
                    => 'CREATE INDEX idx_entry_label_rule ON entry_label (rule_id) WHERE rule_id IS NOT NULL',
                'idx_rule_label' => 'CREATE INDEX idx_rule_label ON rule (label_id)',
                'idx_rule_user' => 'CREATE INDEX idx_rule_user ON rule (user_id)',
                'uniq_rule_user_action_target_kind_term' => 'CREATE UNIQUE INDEX uniq_rule_user_action_target_kind_term'
                    . ' ON rule (user_id, action, action_target_id, kind, normalized_term)',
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
                'CREATE TABLE rule (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,'
                    . " action VARCHAR(16) DEFAULT 'mute' NOT NULL, kind VARCHAR(16) NOT NULL,"
                    . ' term VARCHAR(100) NOT NULL, normalized_term VARCHAR(255) NOT NULL,'
                    . ' created_at DATETIME NOT NULL, user_id INTEGER NOT NULL,'
                    . ' matched_up_to_entry_id INTEGER DEFAULT 0 NOT NULL,'
                    . ' backfill_ceiling_entry_id INTEGER DEFAULT 0 NOT NULL)',
                'CREATE INDEX idx_rule_user ON rule (user_id)',
                'CREATE UNIQUE INDEX uniq_rule_user_action_kind_term ON rule (user_id, action, kind, normalized_term)',
                'CREATE TABLE entry_label (label_id INTEGER NOT NULL, entry_id INTEGER NOT NULL,'
                    . ' labeled_at DATETIME NOT NULL, PRIMARY KEY (label_id, entry_id),'
                    . ' CONSTRAINT FK_8ABD334E33B92F39 FOREIGN KEY (label_id) REFERENCES label (id) ON DELETE CASCADE,'
                    . ' CONSTRAINT FK_8ABD334EBA364942 FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE)',
                'CREATE INDEX IDX_8ABD334E33B92F39 ON entry_label (label_id)',
                'CREATE INDEX idx_entry_label_entry ON entry_label (entry_id)',
                'INSERT INTO entry (id) VALUES (21), (22), (23)',
                'INSERT INTO label (id) VALUES (5), (6)',
                'INSERT INTO rule (id, user_id, kind, term, normalized_term, created_at) VALUES'
                    . " (3, 1, 'words', 'Bayern', 'bayern', '2026-12-01 09:00:00')",
                'INSERT INTO entry_label (label_id, entry_id, labeled_at) VALUES'
                    . " (5, 21, '2026-12-01 10:00:00'), (5, 22, '2026-12-01 11:00:00'),"
                    . " (6, 21, '2026-12-01 12:00:00')",
            ] as $statement
        ) {
            $connection->executeStatement($statement);
        }

        return $connection;
    }

    private function insertLabelRule(int $ruleId, int $labelId): void
    {
        $this->connection->insert('rule', [
            'id' => $ruleId,
            'user_id' => 1,
            'action' => 'label',
            'label_id' => $labelId,
            'action_target_id' => $labelId,
            'kind' => 'words',
            'term' => 'Bayern',
            'normalized_term' => 'bayern',
            'created_at' => '2026-12-02 10:00:00',
        ]);
    }

    private function insertRuleLabel(int $ruleId, int $labelId, int $entryId): void
    {
        $this->connection->insert('entry_label', [
            'label_id' => $labelId,
            'entry_id' => $entryId,
            'labeled_at' => '2026-12-02 10:00:00',
            'rule_id' => $ruleId,
        ]);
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

    private function buildMigration(Connection $connection): Version20261225090000
    {
        return new Version20261225090000($connection, new NullLogger());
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

    /** @return list<list<array<string, mixed>>> */
    private function readOldRows(): array
    {
        return [
            $this->connection->fetchAllAssociative('SELECT * FROM rule ORDER BY id'),
            $this->connection->fetchAllAssociative('SELECT * FROM entry_label ORDER BY 1, 2'),
        ];
    }
}
