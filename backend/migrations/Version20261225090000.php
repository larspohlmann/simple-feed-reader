<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\AbstractMigration;

/** MySQL gets each algorithm by name: a server with old_alter_table=ON would copy the table otherwise. */
final class Version20261225090000 extends AbstractMigration
{
    private const string OLD_UNIQUE_INDEX = 'uniq_rule_user_action_kind_term';

    private const string NEW_UNIQUE_INDEX = 'uniq_rule_user_action_target_kind_term';

    private const string ENTRY_LABEL_RULE_INDEX = 'idx_entry_label_rule';

    /** The nullable column each table gains, and what it refers to. */
    private const array REFERENCES = [
        'rule' => [
            'column' => 'label_id',
            'target' => 'label',
            'foreignKey' => 'FK_46D8ACCC33B92F39',
            'index' => 'idx_rule_label',
        ],
        'entry_label' => [
            'column' => 'rule_id',
            'target' => 'rule',
            'foreignKey' => 'FK_8ABD334E744E0351',
            'index' => self::ENTRY_LABEL_RULE_INDEX,
        ],
    ];

    private const array REMOVAL_INDEXES = [
        'IDX_580D91BE33B92F39' => 'label_id',
        'idx_entry_label_removal_entry' => 'entry_id',
    ];

    public function getDescription(): string
    {
        return 'Store which rule set a label, which label a rule sets, and which labels were taken off by hand (#3219).';
    }

    /** Never skips: a skipped version stays unrecorded, and prod-start.sh stops on one. */
    public function up(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $rules = $this->describe('rule');

        if (!$rules->hasColumn('action_target_id')) {
            $this->addSql(
                $this->isMySql()
                    ? 'ALTER TABLE rule ADD COLUMN action_target_id INT DEFAULT 0 NOT NULL, ALGORITHM=INSTANT'
                    : 'ALTER TABLE rule ADD COLUMN action_target_id INTEGER DEFAULT 0 NOT NULL',
            );
        }
        $this->replaceUniqueIndex(
            $rules,
            self::OLD_UNIQUE_INDEX,
            self::NEW_UNIQUE_INDEX,
            'user_id, action, action_target_id, kind, normalized_term',
        );
        // Version20261227120000 replaces entry_label.rule_id by that table.
        $isRuleColumnReplaced = $this->sm->tablesExist(['entry_label_rule']);
        foreach ($isRuleColumnReplaced ? ['rule'] : array_keys(self::REFERENCES) as $table) {
            $this->isMySql() ? $this->addMySqlReference($table) : $this->addSqliteReference($table);
        }
        $this->createRemovalTable();
    }

    /** The old tables hold no label rule, and would take a label a rule set for one set by hand: both go. */
    public function down(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $rules = $this->describe('rule');

        if ($this->describe('entry_label')->hasColumn('rule_id')) {
            $this->addSql('DELETE FROM entry_label WHERE rule_id IS NOT NULL');
            $this->dropReference('entry_label');
        }
        if ($rules->hasColumn('label_id')) {
            $this->addSql('DELETE FROM rule WHERE label_id IS NOT NULL');
            $this->dropReference('rule');
        }
        $this->replaceUniqueIndex(
            $rules,
            self::NEW_UNIQUE_INDEX,
            self::OLD_UNIQUE_INDEX,
            'user_id, action, kind, normalized_term',
        );
        if ($rules->hasColumn('action_target_id')) {
            $this->addSql('ALTER TABLE rule DROP COLUMN action_target_id');
        }
        if ($this->sm->tablesExist(['entry_label_removal'])) {
            $this->addSql('DROP TABLE entry_label_removal');
        }

        $this->skipIf([] === $this->getSql(), 'Not applied.');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    /** @param key-of<self::REFERENCES> $name */
    private function addMySqlReference(string $name): void
    {
        $table = $this->describe($name);
        ['column' => $column, 'target' => $target, 'foreignKey' => $foreignKey, 'index' => $index]
            = self::REFERENCES[$name];
        if (!$table->hasColumn($column)) {
            $this->addSql(\sprintf('ALTER TABLE %s ADD COLUMN %s INT DEFAULT NULL, ALGORITHM=INSTANT', $name, $column));
        }
        if ($table->hasForeignKey($foreignKey)) {
            return;
        }
        // With the checks on, MySQL adds the key by copying the table; the column holds only NULLs here.
        // Should the ALTER fail, the checks stay off for the rest of that connection, which the failed run then ends.
        $this->addSql('SET @foreign_key_checks_before = @@SESSION.foreign_key_checks');
        $this->addSql('SET SESSION foreign_key_checks = 0');
        $this->addSql(\sprintf(
            'ALTER TABLE %1$s ADD INDEX %2$s (%3$s), ADD CONSTRAINT %4$s FOREIGN KEY (%3$s)'
            . ' REFERENCES %5$s (id) ON DELETE CASCADE, ALGORITHM=INPLACE',
            $name,
            $index,
            $column,
            $foreignKey,
            $target,
        ));
        $this->addSql('SET SESSION foreign_key_checks = @foreign_key_checks_before');
    }

    /** @param key-of<self::REFERENCES> $name */
    private function addSqliteReference(string $name): void
    {
        $table = $this->describe($name);
        ['column' => $column, 'target' => $target, 'foreignKey' => $foreignKey, 'index' => $index]
            = self::REFERENCES[$name];
        if (!$table->hasColumn($column)) {
            // Named: a second unnamed key makes DBAL's comparator rebuild the table in every later migration.
            $this->addSql(\sprintf(
                'ALTER TABLE %s ADD COLUMN %s INTEGER DEFAULT NULL CONSTRAINT %s REFERENCES %s (id)'
                . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE',
                $name,
                $column,
                $foreignKey,
                $target,
            ));
        }
        if ($table->hasIndex($index)) {
            return;
        }
        // Partial: with NULLs in the index, ANALYZE can rate it selective for hand labels.
        $condition = self::ENTRY_LABEL_RULE_INDEX === $index ? ' WHERE rule_id IS NOT NULL' : '';
        $this->addSql(\sprintf('CREATE INDEX %s ON %s (%s)%s', $index, $name, $column, $condition));
    }

    /** @param key-of<self::REFERENCES> $name */
    private function dropReference(string $name): void
    {
        ['column' => $column, 'foreignKey' => $foreignKey, 'index' => $index] = self::REFERENCES[$name];
        if ($this->isMySql()) {
            $this->addSql(\sprintf(
                'ALTER TABLE %s DROP FOREIGN KEY %s, DROP INDEX %s, DROP COLUMN %s',
                $name,
                $foreignKey,
                $index,
                $column,
            ));

            return;
        }
        $this->addSql('DROP INDEX IF EXISTS ' . $index);
        $this->addSql(\sprintf('ALTER TABLE %s DROP COLUMN %s', $name, $column));
    }

    private function replaceUniqueIndex(Table $rules, string $from, string $to, string $columns): void
    {
        if ($rules->hasIndex($to)) {
            return;
        }
        if ($this->isMySql()) {
            $this->addSql(\sprintf(
                'ALTER TABLE rule ADD UNIQUE INDEX %s (%s), DROP INDEX %s, ALGORITHM=INPLACE',
                $to,
                $columns,
                $from,
            ));

            return;
        }
        $this->addSql('DROP INDEX IF EXISTS ' . $from);
        $this->addSql(\sprintf('CREATE UNIQUE INDEX %s ON rule (%s)', $to, $columns));
    }

    private function createRemovalTable(): void
    {
        $exists = $this->sm->tablesExist(['entry_label_removal']);
        if (!$exists) {
            $this->addSql(\sprintf(
                'CREATE TABLE entry_label_removal (label_id %1$s NOT NULL, entry_id %1$s NOT NULL,'
                . ' PRIMARY KEY (label_id, entry_id), CONSTRAINT FK_580D91BE33B92F39 FOREIGN KEY (label_id)'
                . ' REFERENCES label (id) ON DELETE CASCADE%2$s, CONSTRAINT FK_580D91BEBA364942'
                . ' FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE%2$s)%3$s',
                ...$this->isMySql()
                    ? ['INT', '', ' DEFAULT CHARACTER SET utf8mb4']
                    : ['INTEGER', ' NOT DEFERRABLE INITIALLY IMMEDIATE', ''],
            ));
        }
        foreach (self::REMOVAL_INDEXES as $index => $column) {
            if (!$exists || !$this->describe('entry_label_removal')->hasIndex($index)) {
                $this->addSql(\sprintf('CREATE INDEX %s ON entry_label_removal (%s)', $index, $column));
            }
        }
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
