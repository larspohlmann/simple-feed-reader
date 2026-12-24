<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Index\IndexedColumn;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** MySQL gets algorithm and lock by name: with old_alter_table=ON it would copy the largest table and block writes. */
final class Version20261226090000 extends AbstractMigration
{
    private const string INDEX = 'idx_entry_fold_keys';

    private const array COLUMNS = ['id', 'feed_id', 'parent_id', 'canonical_item_id', 'published_at', 'url_hash'];

    private const string DATE_COLUMN = 'effective_date';

    public function getDescription(): string
    {
        return 'Append the date to the index of the label counts, which now ask what is unread (#3228).';
    }

    public function up(Schema $schema): void
    {
        $this->replaceIndex([...self::COLUMNS, self::DATE_COLUMN]);
    }

    public function down(Schema $schema): void
    {
        $this->replaceIndex(self::COLUMNS);
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    /** @param list<string> $columns */
    private function replaceIndex(array $columns): void
    {
        $presentColumns = $this->readIndexColumns();
        $this->skipIf($presentColumns === $columns, 'The index has these columns already.');

        $columnList = implode(', ', $columns);
        if ($this->isMySql()) {
            $this->addSql(\sprintf(
                'ALTER TABLE entry %sADD INDEX %s (%s), ALGORITHM=INPLACE, LOCK=NONE',
                $presentColumns === [] ? '' : \sprintf('DROP INDEX %s, ', self::INDEX),
                self::INDEX,
                $columnList,
            ));

            return;
        }
        $this->addSql(\sprintf('DROP INDEX IF EXISTS %s', self::INDEX));
        $this->addSql(\sprintf('CREATE INDEX %s ON entry (%s)', self::INDEX, $columnList));
    }

    /**
     * Not $schema: reading it makes the executor diff the SQLite inline FKs and rebuild the tables.
     *
     * @return list<string> none when the table lacks the index
     */
    private function readIndexColumns(): array
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
        $entry = $this->sm->introspectTableByUnquotedName('entry');
        if (!$entry->hasIndex(self::INDEX)) {
            return [];
        }

        return array_map(
            static fn (IndexedColumn $column): string => $column->getColumnName()->getIdentifier()->getValue(),
            $entry->getIndex(self::INDEX)->getIndexedColumns(),
        );
    }

    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
