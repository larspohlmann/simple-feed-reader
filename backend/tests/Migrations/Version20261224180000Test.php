<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\SkipMigration;
use DoctrineMigrations\Version20261224180000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261224180000Test extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261224180000.php';
        $this->connection = $this->openSeededDatabase();
    }

    public function testUpKeepsEveryTermLinkAndMutedPost(): void
    {
        $this->migrateUp($this->connection);

        $this->assertMigrated($this->connection);
    }

    public function testUpGivesTheIndexesTheirNewNames(): void
    {
        $this->migrateUp($this->connection);

        $this->assertIndexesRenamed($this->connection);
    }

    public function testUpRefusesASecondRuleWithTheSameActionAndCondition(): void
    {
        $this->migrateUp($this->connection);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->connection->executeStatement(
            'INSERT INTO rule (user_id, action, kind, term, normalized_term, created_at)'
            . " VALUES (1, 'mute', 'words', 'BAYERN', 'bayern', '2026-12-02 10:00:00')",
        );
    }

    public function testUpAcceptsTheSameConditionUnderAnotherAction(): void
    {
        $this->migrateUp($this->connection);

        $this->connection->executeStatement(
            'INSERT INTO rule (user_id, action, kind, term, normalized_term, created_at)'
            . " VALUES (1, 'other', 'words', 'Bayern', 'bayern', '2026-12-02 10:00:00')",
        );

        self::assertSame(
            ['mute', 'other'],
            $this->connection->fetchFirstColumn(
                "SELECT action FROM rule WHERE user_id = 1 AND kind = 'words' AND normalized_term = 'bayern' ORDER BY id",
            ),
        );
    }

    public function testDeletingARuleDeletesItsLinksAndMutedPosts(): void
    {
        $this->migrateUp($this->connection);
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');

        $this->connection->delete('rule', ['id' => 7]);

        self::assertSame([], $this->connection->fetchAllNumeric('SELECT * FROM rule_subscription'));
        self::assertSame([[3]], $this->connection->fetchAllNumeric('SELECT rule_id FROM muted_entry'));
    }

    public function testDownRestoresTheOldTables(): void
    {
        $schemaBefore = $this->readSchema();
        $rowsBefore = $this->readOldRows();
        $this->migrateUp($this->connection);

        $migration = $this->buildMigration($this->connection);
        $migration->down(new Schema());
        $this->execute($this->connection, $migration);

        self::assertSame($schemaBefore, $this->readSchema());
        self::assertSame($rowsBefore, $this->readOldRows());
    }

    public function testUpSkipsWhenAlreadyApplied(): void
    {
        $this->migrateUp($this->connection);

        $this->expectException(SkipMigration::class);

        $this->buildMigration($this->connection)->up(new Schema());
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

        for ($done = 1; $done < $statementCount; $done++) {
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
                [3, 1, 'mute', 'words', 'Bayern', 'bayern', 1, 40, 50],
                [7, 1, 'mute', 'account', '@Alice', 'alice', 0, 50, 50],
            ],
            $connection->fetchAllNumeric(
                'SELECT id, user_id, action, kind, term, normalized_term, all_feeds, matched_up_to_entry_id,'
                . ' backfill_ceiling_entry_id FROM rule ORDER BY id',
            ),
        );
        self::assertSame(
            [[7, 11], [7, 12]],
            $connection->fetchAllNumeric('SELECT rule_id, subscription_id FROM rule_subscription ORDER BY 1, 2'),
        );
        self::assertSame(
            [[1, 21, '2026-12-01 10:00:00', 3], [1, 22, '2026-12-01 11:00:00', 7]],
            $connection->fetchAllNumeric('SELECT user_id, entry_id, muted_at, rule_id FROM muted_entry ORDER BY 1, 2'),
        );
        $this->assertIndexesRenamed($connection);
    }

    private function assertIndexesRenamed(Connection $connection): void
    {
        self::assertSame(
            [
                'IDX_25048CBD744E0351' => 'rule_subscription',
                'IDX_25048CBD9A1887DC' => 'rule_subscription',
                'IDX_BAC1A0B0A76ED395' => 'muted_entry',
                'idx_muted_entry_entry' => 'muted_entry',
                'idx_muted_entry_rule' => 'muted_entry',
                'idx_rule_user' => 'rule',
                'uniq_rule_user_action_kind_term' => 'rule',
            ],
            $this->readIndexes($connection),
        );
    }

    private function openSeededDatabase(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (
            [
                'CREATE TABLE muted_term (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, kind VARCHAR(16) NOT NULL,'
                    . ' term VARCHAR(100) NOT NULL, normalized_term VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL,'
                    . ' matched_up_to_entry_id INTEGER DEFAULT 0 NOT NULL,'
                    . ' backfill_ceiling_entry_id INTEGER DEFAULT 0 NOT NULL, user_id INTEGER NOT NULL,'
                    . ' all_feeds BOOLEAN DEFAULT 1 NOT NULL)',
                'CREATE INDEX idx_muted_term_user ON muted_term (user_id)',
                'CREATE UNIQUE INDEX uniq_muted_term_user_kind_term ON muted_term (user_id, kind, normalized_term)',
                'CREATE TABLE muted_term_subscription (muted_term_id INTEGER NOT NULL, subscription_id INTEGER NOT NULL,'
                    . ' PRIMARY KEY (muted_term_id, subscription_id), CONSTRAINT FK_A70919209DBE3F43'
                    . ' FOREIGN KEY (muted_term_id) REFERENCES muted_term (id) ON DELETE CASCADE)',
                'CREATE INDEX IDX_A70919209DBE3F43 ON muted_term_subscription (muted_term_id)',
                'CREATE INDEX IDX_A70919209A1887DC ON muted_term_subscription (subscription_id)',
                'CREATE TABLE muted_entry (muted_at DATETIME NOT NULL, user_id INTEGER NOT NULL,'
                    . ' entry_id INTEGER NOT NULL, muted_term_id INTEGER NOT NULL, PRIMARY KEY (user_id, entry_id),'
                    . ' CONSTRAINT FK_BAC1A0B09DBE3F43 FOREIGN KEY (muted_term_id) REFERENCES muted_term (id)'
                    . ' ON DELETE CASCADE)',
                'CREATE INDEX IDX_BAC1A0B0A76ED395 ON muted_entry (user_id)',
                'CREATE INDEX idx_muted_entry_entry ON muted_entry (entry_id)',
                'CREATE INDEX idx_muted_entry_term ON muted_entry (muted_term_id)',
                'INSERT INTO muted_term (id, user_id, kind, term, normalized_term, created_at, all_feeds,'
                    . ' matched_up_to_entry_id, backfill_ceiling_entry_id) VALUES'
                    . " (3, 1, 'words', 'Bayern', 'bayern', '2026-12-01 09:00:00', 1, 40, 50),"
                    . " (7, 1, 'account', '@Alice', 'alice', '2026-12-01 09:30:00', 0, 50, 50)",
                'INSERT INTO muted_term_subscription (muted_term_id, subscription_id) VALUES (7, 11), (7, 12)',
                'INSERT INTO muted_entry (user_id, entry_id, muted_term_id, muted_at) VALUES'
                    . " (1, 21, 3, '2026-12-01 10:00:00'), (1, 22, 7, '2026-12-01 11:00:00')",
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

    private function buildMigration(Connection $connection): Version20261224180000
    {
        return new Version20261224180000($connection, new NullLogger());
    }

    private function execute(Connection $connection, Version20261224180000 $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }

    /** @return array<mixed> table by index name */
    private function readIndexes(Connection $connection): array
    {
        return $connection->fetchAllKeyValue(
            "SELECT name, tbl_name FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL ORDER BY name",
        );
    }

    /** @return array<mixed> definition by table or index name, without the quotes a rename adds */
    private function readSchema(): array
    {
        return $this->connection->fetchAllKeyValue(
            "SELECT name, replace(sql, '\"', '') FROM sqlite_master WHERE sql IS NOT NULL ORDER BY name",
        );
    }

    /** @return list<list<array<string, mixed>>> */
    private function readOldRows(): array
    {
        return [
            $this->connection->fetchAllAssociative('SELECT * FROM muted_term ORDER BY id'),
            $this->connection->fetchAllAssociative('SELECT * FROM muted_term_subscription ORDER BY 1, 2'),
            $this->connection->fetchAllAssociative('SELECT * FROM muted_entry ORDER BY 1, 2, 3'),
        ];
    }
}
