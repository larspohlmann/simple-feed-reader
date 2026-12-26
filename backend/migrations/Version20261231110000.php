<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Repository\DatabasePlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Index\IndexedColumn;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231110000 extends AbstractMigration
{
    private const string INDEX = 'idx_entry_feed_root';
    private const string OLD_INDEX_COLUMNS = 'feed_id, parent_id, effective_date, canonical_item_id';
    private const string NEW_INDEX_COLUMNS = self::OLD_INDEX_COLUMNS . ', traits';

    private const array ORIGINS = [
        'http://www.youtube.com', 'http://youtube.com', 'http://m.youtube.com',
        'https://www.youtube.com', 'https://youtube.com', 'https://m.youtube.com',
    ];

    public function getDescription(): string
    {
        return 'Store the traits of each entry, and mark the YouTube Shorts (#3285).';
    }

    public function up(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $entries = $this->describeEntries();
        $this->skipIf($this->hasTraitsInIndex($entries), 'Already applied.');

        if (!$entries->hasColumn('traits')) {
            $this->addSql('ALTER TABLE entry ADD COLUMN traits INTEGER DEFAULT 0 NOT NULL');
        }
        $this->markStoredShorts();
        $this->replaceIndex($entries, self::NEW_INDEX_COLUMNS);
    }

    public function down(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $entries = $this->describeEntries();
        $this->skipIf(!$entries->hasColumn('traits'), 'Not applied.');

        $this->replaceIndex($entries, self::OLD_INDEX_COLUMNS);
        $this->addSql('ALTER TABLE entry DROP COLUMN traits');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !DatabasePlatform::isMySql($this->connection);
    }

    /** Through the feeds of YouTube: `entry` has no index on the address, and reading all of it takes far longer. */
    private function markStoredShorts(): void
    {
        // Eleven underscores: the video id.
        $matches = array_map(
            static fn (string $origin): string => \sprintf("url LIKE '%s/shorts/___________%%'", $origin),
            self::ORIGINS,
        );
        $this->addSql(\sprintf(
            "UPDATE entry SET traits = 1 WHERE feed_id IN (SELECT id FROM feed WHERE url LIKE '%%youtube.com/%%') AND (%s)",
            implode(' OR ', $matches),
        ));
    }

    /** SQLite changes the index on its own, so the table and its search triggers are not rebuilt. */
    private function replaceIndex(Table $entries, string $columns): void
    {
        $exists = $entries->hasIndex(self::INDEX);
        if (DatabasePlatform::isMySql($this->connection)) {
            $drop = $exists ? 'DROP INDEX ' . self::INDEX . ', ' : '';
            $this->addSql(\sprintf('ALTER TABLE entry %sADD INDEX %s (%s)', $drop, self::INDEX, $columns));

            return;
        }
        if ($exists) {
            $this->addSql('DROP INDEX ' . self::INDEX);
        }
        $this->addSql(\sprintf('CREATE INDEX %s ON entry (%s)', self::INDEX, $columns));
    }

    private function hasTraitsInIndex(Table $entries): bool
    {
        return $entries->hasIndex(self::INDEX) && array_any(
            $entries->getIndex(self::INDEX)->getIndexedColumns(),
            static fn (IndexedColumn $column): bool
                => $column->getColumnName()->getIdentifier()->getValue() === 'traits',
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
            !DatabasePlatform::isMySql($this->connection) && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
