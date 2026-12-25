<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\AbstractMigration;

/** MySQL gets each algorithm by name: a server with old_alter_table=ON would copy the table otherwise. */
final class Version20261227120000 extends AbstractMigration
{
    private const string FOREIGN_KEY = 'FK_8ABD334E744E0351';

    private const string INDEX = 'idx_entry_label_rule';

    private const array RULE_TABLE_INDEXES = [
        'IDX_124A7032744E0351' => 'rule_id',
        'idx_entry_label_rule_entry' => 'entry_id',
    ];

    public function getDescription(): string
    {
        return 'Store every rule that sets a label on an article, and let label rules match older articles again (#3233).';
    }

    /**
     * The column goes last: while it is there, a run that broke off starts over, and no step minds a repetition.
     * Without it only the table can be missing, after a broken-off down() of Version20261225090000. Never skips: a
     * skipped version stays unrecorded.
     */
    public function up(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $labels = $this->describe('entry_label');
        $this->createRuleTable();
        if (!$labels->hasColumn('rule_id')) {
            return;
        }

        $this->addSql(\sprintf(
            'INSERT %s INTO entry_label_rule (rule_id, entry_id)'
            . ' SELECT rule_id, entry_id FROM entry_label WHERE rule_id IS NOT NULL',
            $this->isMySql() ? 'IGNORE' : 'OR IGNORE',
        ));
        // The ceiling Rule::startBackfill() opens: the next pass fixes it.
        $this->addSql(
            'UPDATE rule SET matched_up_to_entry_id = 0, backfill_ceiling_entry_id = 2147483647'
            . " WHERE action = 'label'",
        );
        $this->isMySql() ? $this->dropMySqlReference($labels) : $this->dropSqliteReference();
    }

    /** The old table names one rule for each label: the lowest, which is the one that would have come first. */
    public function down(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $this->skipIf(!$this->sm->tablesExist(['entry_label_rule']), 'Not applied.');

        $labels = $this->describe('entry_label');
        $this->isMySql() ? $this->addMySqlReference($labels) : $this->addSqliteReference($labels);
        $this->addSql(
            'UPDATE entry_label SET rule_id = (SELECT MIN(holder.rule_id) FROM entry_label_rule holder'
            . ' JOIN rule ON rule.id = holder.rule_id'
            . ' WHERE holder.entry_id = entry_label.entry_id AND rule.label_id = entry_label.label_id)'
            . ' WHERE by_hand = 0',
        );
        $this->addSql('DROP TABLE entry_label_rule');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    private function createRuleTable(): void
    {
        $exists = $this->sm->tablesExist(['entry_label_rule']);
        if (!$exists) {
            $this->addSql(\sprintf(
                'CREATE TABLE entry_label_rule (rule_id %1$s NOT NULL, entry_id %1$s NOT NULL,'
                . ' PRIMARY KEY (rule_id, entry_id), CONSTRAINT FK_124A7032744E0351 FOREIGN KEY (rule_id)'
                . ' REFERENCES rule (id) ON DELETE CASCADE%2$s, CONSTRAINT FK_124A7032BA364942'
                . ' FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE%2$s)%3$s',
                ...$this->isMySql()
                    ? ['INT', '', ' DEFAULT CHARACTER SET utf8mb4']
                    : ['INTEGER', ' NOT DEFERRABLE INITIALLY IMMEDIATE', ''],
            ));
        }
        foreach (self::RULE_TABLE_INDEXES as $index => $column) {
            if (!$exists || !$this->describe('entry_label_rule')->hasIndex($index)) {
                $this->addSql(\sprintf('CREATE INDEX %s ON entry_label_rule (%s)', $index, $column));
            }
        }
    }

    /** In two steps: MySQL drops a column without rewriting the table only once no index holds it. */
    private function dropMySqlReference(Table $labels): void
    {
        if ($labels->hasForeignKey(self::FOREIGN_KEY)) {
            $this->addSql(\sprintf(
                'ALTER TABLE entry_label DROP FOREIGN KEY %s, DROP INDEX %s, ALGORITHM=INPLACE',
                self::FOREIGN_KEY,
                self::INDEX,
            ));
        }
        $this->addSql('ALTER TABLE entry_label DROP COLUMN rule_id, ALGORITHM=INSTANT');
    }

    private function dropSqliteReference(): void
    {
        $this->addSql('DROP INDEX IF EXISTS ' . self::INDEX);
        $this->addSql('ALTER TABLE entry_label DROP COLUMN rule_id');
    }

    private function addMySqlReference(Table $labels): void
    {
        if (!$labels->hasColumn('rule_id')) {
            $this->addSql('ALTER TABLE entry_label ADD COLUMN rule_id INT DEFAULT NULL, ALGORITHM=INSTANT');
        }
        if ($labels->hasForeignKey(self::FOREIGN_KEY)) {
            return;
        }
        // With the checks on, MySQL adds the key by copying the table; the column holds only NULLs here.
        // Should the ALTER fail, the checks stay off for the rest of that connection, which the failed run then ends.
        $this->addSql('SET @foreign_key_checks_before = @@SESSION.foreign_key_checks');
        $this->addSql('SET SESSION foreign_key_checks = 0');
        $this->addSql(\sprintf(
            'ALTER TABLE entry_label ADD INDEX %s (rule_id), ADD CONSTRAINT %s FOREIGN KEY (rule_id)'
            . ' REFERENCES rule (id) ON DELETE CASCADE, ALGORITHM=INPLACE',
            self::INDEX,
            self::FOREIGN_KEY,
        ));
        $this->addSql('SET SESSION foreign_key_checks = @foreign_key_checks_before');
    }

    private function addSqliteReference(Table $labels): void
    {
        if (!$labels->hasColumn('rule_id')) {
            // Named: a second unnamed key makes DBAL's comparator rebuild the table in every later migration.
            $this->addSql(\sprintf(
                'ALTER TABLE entry_label ADD COLUMN rule_id INTEGER DEFAULT NULL CONSTRAINT %s REFERENCES rule (id)'
                . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE',
                self::FOREIGN_KEY,
            ));
        }
        $this->addSql('DROP INDEX IF EXISTS ' . self::INDEX);
        $this->addSql(\sprintf(
            'CREATE INDEX %s ON entry_label (rule_id) WHERE rule_id IS NOT NULL',
            self::INDEX,
        ));
    }

    /** Not $schema: reading it makes the executor diff the SQLite inline FKs and rebuild the tables. */
    private function describe(string $name): Table
    {
        return $this->sm->introspectTableByUnquotedName($name);
    }

    private function requireSupportedPlatform(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }

    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
