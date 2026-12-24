<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224150000 extends AbstractMigration
{
    private const string FILL_SOURCES = ' JOIN entry e ON e.id = el.entry_id JOIN label l ON l.id = el.label_id'
        . ' LEFT JOIN entry_state es ON es.entry_id = el.entry_id AND es.user_id = l.user_id';

    public function getDescription(): string
    {
        return 'Store when a label was added to an article (#3215).';
    }

    public function up(Schema $schema): void
    {
        $table = $this->introspectEntryLabel();
        $hasColumn = $table->hasColumn('labeled_at');
        $this->skipIf($hasColumn && $table->getColumn('labeled_at')->getNotnull(), 'Already applied.');

        if (!$this->isMySql()) {
            $this->rebuildSqliteTable();

            return;
        }
        if (!$hasColumn) {
            $this->addSql('ALTER TABLE entry_label ADD labeled_at DATETIME DEFAULT NULL');
        }
        $this->addSql(
            'UPDATE entry_label el' . self::FILL_SOURCES
            . ' SET el.labeled_at = ' . $this->buildFillDate('GREATEST') . ' WHERE el.labeled_at IS NULL',
        );
        $this->addSql('ALTER TABLE entry_label MODIFY labeled_at DATETIME NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->introspectEntryLabel()->hasColumn('labeled_at'), 'Not applied.');

        $this->addSql('ALTER TABLE entry_label DROP COLUMN labeled_at');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    private function rebuildSqliteTable(): void
    {
        $this->addSql(
            'CREATE TABLE entry_label_dated (label_id INTEGER NOT NULL, entry_id INTEGER NOT NULL, '
            . 'labeled_at DATETIME NOT NULL, PRIMARY KEY (label_id, entry_id), '
            . 'CONSTRAINT FK_8ABD334E33B92F39 FOREIGN KEY (label_id) REFERENCES label (id) '
            . 'ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, '
            . 'CONSTRAINT FK_8ABD334EBA364942 FOREIGN KEY (entry_id) REFERENCES entry (id) '
            . 'ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)',
        );
        $this->addSql(
            'INSERT INTO entry_label_dated (label_id, entry_id, labeled_at) SELECT el.label_id, el.entry_id, '
            . $this->buildFillDate('MAX') . ' FROM entry_label el' . self::FILL_SOURCES,
        );
        $this->addSql('DROP TABLE entry_label');
        $this->addSql('ALTER TABLE entry_label_dated RENAME TO entry_label');
        $this->addSql('CREATE INDEX IDX_8ABD334E33B92F39 ON entry_label (label_id)');
        $this->addSql('CREATE INDEX idx_entry_label_entry ON entry_label (entry_id)');
    }

    /** Both engines' larger-of function answers null when either date is null. */
    private function buildFillDate(string $largerOf): string
    {
        return \sprintf(
            'COALESCE(%s(es.favorited_at, es.kept_at), es.favorited_at, es.kept_at, e.effective_date)',
            $largerOf,
        );
    }

    /** Not $schema: reading it makes the executor diff the SQLite inline FKs and rebuild the tables. */
    private function introspectEntryLabel(): Table
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );

        return $this->connection->createSchemaManager()->introspectTable('entry_label');
    }

    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
