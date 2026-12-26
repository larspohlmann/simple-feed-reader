<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Index\IndexedColumn;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231090000 extends AbstractMigration
{
    private const string INDEX = 'idx_entry_feed_root';
    private const string OLD_INDEX_COLUMNS = 'feed_id, parent_id, effective_date, canonical_item_id';
    private const string NEW_INDEX_COLUMNS = self::OLD_INDEX_COLUMNS . ', is_short';

    private const array ORIGINS = [
        'http://www.youtube.com', 'http://youtube.com', 'http://m.youtube.com',
        'https://www.youtube.com', 'https://youtube.com', 'https://m.youtube.com',
    ];

    public function getDescription(): string
    {
        return 'Mark each entry that is a YouTube Short (#3283).';
    }

    public function up(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $entries = $this->describeEntries();
        $this->skipIf($this->indexCarriesTheMark($entries), 'Already applied.');

        if (!$entries->hasColumn('is_short')) {
            $type = $this->isMySql() ? 'TINYINT(1)' : 'BOOLEAN';
            $this->addSql(\sprintf('ALTER TABLE entry ADD COLUMN is_short %s DEFAULT 0 NOT NULL', $type));
        }
        $this->markStoredShorts();
        $this->replaceIndex($entries, self::NEW_INDEX_COLUMNS);
    }

    public function down(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $entries = $this->describeEntries();
        $this->skipIf(!$entries->hasColumn('is_short'), 'Not applied.');

        $this->replaceIndex($entries, self::OLD_INDEX_COLUMNS);
        $this->addSql('ALTER TABLE entry DROP COLUMN is_short');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    private function markStoredShorts(): void
    {
        // Eleven underscores: the video id.
        $matches = array_map(
            static fn (string $origin): string => \sprintf("url LIKE '%s/shorts/___________%%'", $origin),
            self::ORIGINS,
        );
        $this->addSql('UPDATE entry SET is_short = 1 WHERE ' . implode(' OR ', $matches));
    }

    /** SQLite changes the index on its own, so the table and its search triggers are not rebuilt. */
    private function replaceIndex(Table $entries, string $columns): void
    {
        $exists = $entries->hasIndex(self::INDEX);
        if ($this->isMySql()) {
            $drop = $exists ? 'DROP INDEX ' . self::INDEX . ', ' : '';
            $this->addSql(\sprintf('ALTER TABLE entry %sADD INDEX %s (%s)', $drop, self::INDEX, $columns));

            return;
        }
        if ($exists) {
            $this->addSql('DROP INDEX ' . self::INDEX);
        }
        $this->addSql(\sprintf('CREATE INDEX %s ON entry (%s)', self::INDEX, $columns));
    }

    private function indexCarriesTheMark(Table $entries): bool
    {
        return $entries->hasIndex(self::INDEX) && array_any(
            $entries->getIndex(self::INDEX)->getIndexedColumns(),
            static fn (IndexedColumn $column): bool
                => $column->getColumnName()->getIdentifier()->getValue() === 'is_short',
        );
    }

    /** Not $schema: reading it makes the executor diff the SQLite inline FKs and rebuild the tables. */
    private function describeEntries(): Table
    {
        return $this->sm->introspectTableByUnquotedName('entry');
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
