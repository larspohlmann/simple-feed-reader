<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Name the muted-term tables after rules and store what a rule does (#3219).';
    }

    public function up(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $rules = $this->describeAs('rule', 'muted_term');
        $links = $this->describeAs('rule_subscription', 'muted_term_subscription');
        $mutedEntries = $this->describe('muted_entry');

        $this->renameTables(['muted_term' => 'rule', 'muted_term_subscription' => 'rule_subscription']);
        $this->renameColumn($links, 'muted_term_id', 'rule_id');
        $this->renameColumn($mutedEntries, 'muted_term_id', 'rule_id');
        if (!$rules->hasColumn('action')) {
            $this->addSql("ALTER TABLE rule ADD COLUMN action VARCHAR(16) DEFAULT 'mute' NOT NULL");
        }
        $this->renameIndex($rules, 'idx_muted_term_user', 'idx_rule_user', 'user_id');
        $this->replaceUniqueIndex(
            $rules,
            'uniq_muted_term_user_kind_term',
            'uniq_rule_user_action_kind_term',
            'user_id, action, kind, normalized_term',
        );
        $this->renameIndex($links, 'IDX_A70919209DBE3F43', 'IDX_25048CBD744E0351', 'rule_id');
        $this->renameIndex($links, 'IDX_A70919209A1887DC', 'IDX_25048CBD9A1887DC', 'subscription_id');
        $this->renameIndex($mutedEntries, 'idx_muted_entry_term', 'idx_muted_entry_rule', 'rule_id');

        $this->skipIf([] === $this->getSql(), 'Already applied.');
    }

    public function down(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $terms = $this->describeAs('muted_term', 'rule');
        $links = $this->describeAs('muted_term_subscription', 'rule_subscription');
        $mutedEntries = $this->describe('muted_entry');

        $this->renameTables(['rule' => 'muted_term', 'rule_subscription' => 'muted_term_subscription']);
        $this->renameColumn($links, 'rule_id', 'muted_term_id');
        $this->renameColumn($mutedEntries, 'rule_id', 'muted_term_id');
        $this->replaceUniqueIndex(
            $terms,
            'uniq_rule_user_action_kind_term',
            'uniq_muted_term_user_kind_term',
            'user_id, kind, normalized_term',
        );
        if ($terms->hasColumn('action')) {
            $this->addSql('ALTER TABLE muted_term DROP COLUMN action');
        }
        $this->renameIndex($terms, 'idx_rule_user', 'idx_muted_term_user', 'user_id');
        $this->renameIndex($links, 'IDX_25048CBD744E0351', 'IDX_A70919209DBE3F43', 'muted_term_id');
        $this->renameIndex($links, 'IDX_25048CBD9A1887DC', 'IDX_A70919209A1887DC', 'subscription_id');
        $this->renameIndex($mutedEntries, 'idx_muted_entry_rule', 'idx_muted_entry_term', 'muted_term_id');

        $this->skipIf([] === $this->getSql(), 'Not applied.');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    /** @param array<string, string> $names new name by old name */
    private function renameTables(array $names): void
    {
        $pending = [];
        foreach ($names as $from => $to) {
            if ($this->sm->tablesExist([$from])) {
                $pending[$from] = $to;
            }
        }
        if ([] === $pending) {
            return;
        }
        if ($this->isMySql()) {
            $renames = array_map(
                static fn (string $from, string $to): string => $from . ' TO ' . $to,
                array_keys($pending),
                $pending,
            );
            $this->addSql('RENAME TABLE ' . implode(', ', $renames));

            return;
        }
        foreach ($pending as $from => $to) {
            $this->addSql(\sprintf('ALTER TABLE %s RENAME TO %s', $from, $to));
        }
    }

    /** MySQL refuses to rename a foreign key's column by copying, which a server with old_alter_table=ON would do. */
    private function renameColumn(Table $table, string $from, string $to): void
    {
        if ($table->hasColumn($to)) {
            return;
        }
        $this->addSql(\sprintf(
            'ALTER TABLE %s RENAME COLUMN %s TO %s%s',
            $table->getObjectName()->toString(),
            $from,
            $to,
            $this->isMySql() ? ', ALGORITHM=INPLACE' : '',
        ));
    }

    /** SQLite cannot rename an index. */
    private function renameIndex(Table $table, string $from, string $to, string $column): void
    {
        if ($table->hasIndex($to)) {
            return;
        }
        if ($this->isMySql()) {
            $this->addSql(\sprintf('ALTER TABLE %s RENAME INDEX %s TO %s', $table->getObjectName()->toString(), $from, $to));

            return;
        }
        $this->addSql('DROP INDEX IF EXISTS ' . $from);
        $this->addSql(\sprintf('CREATE INDEX %s ON %s (%s)', $to, $table->getObjectName()->toString(), $column));
    }

    private function replaceUniqueIndex(Table $table, string $from, string $to, string $columns): void
    {
        if ($table->hasIndex($to)) {
            return;
        }
        if ($this->isMySql()) {
            $this->addSql(\sprintf(
                'ALTER TABLE %s ADD UNIQUE INDEX %s (%s), DROP INDEX %s',
                $table->getObjectName()->toString(),
                $to,
                $columns,
                $from,
            ));

            return;
        }
        $this->addSql('DROP INDEX IF EXISTS ' . $from);
        $this->addSql(\sprintf('CREATE UNIQUE INDEX %s ON %s (%s)', $to, $table->getObjectName()->toString(), $columns));
    }

    /** The table as it is now, under the name it is about to have: a run that broke off may have renamed it. */
    private function describeAs(string $name, string $previousName): Table
    {
        if (!$this->sm->tablesExist([$previousName])) {
            return $this->describe($name);
        }

        return $this->describe($previousName)->edit()->setUnquotedName($name)->create();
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
