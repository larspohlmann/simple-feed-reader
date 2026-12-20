<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220120000 extends AbstractMigration
{
    private const string FAVORITED_INDEX = 'idx_entry_state_user_favorited_at';
    private const string KEPT_INDEX = 'idx_entry_state_user_kept_at';

    public function getDescription(): string
    {
        return 'Store when an entry was favourited or kept instead of a flag (#3129).';
    }

    public function up(Schema $schema): void
    {
        // Not $schema: reading it makes the executor diff the SQLite inline FKs and rebuild the tables.
        $columns = $this->columnNames();
        $this->skipIf(!\in_array('is_favorite', $columns, true), 'Already applied.');

        $missing = array_values(array_diff(['favorited_at', 'kept_at'], $columns));
        if ($this->isMySql()) {
            $this->upMySql($missing);
        } else {
            $this->upSqlite($missing);
        }
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(\in_array('is_favorite', $this->columnNames(), true), 'Not applied.');

        if ($this->isMySql()) {
            $this->downMySql();
        } else {
            $this->downSqlite();
        }
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    /** @param list<string> $missing */
    private function upMySql(array $missing): void
    {
        if ([] !== $missing) {
            $this->addSql('ALTER TABLE entry_state ' . implode(', ', array_map(
                static fn (string $column): string => \sprintf('ADD %s DATETIME DEFAULT NULL', $column),
                $missing,
            )));
        }
        $this->addSql(
            'UPDATE entry_state es JOIN entry e ON e.id = es.entry_id'
            . ' SET es.favorited_at = CASE WHEN es.is_favorite = 1 THEN e.effective_date END,'
            . ' es.kept_at = CASE WHEN es.is_kept = 1 THEN e.effective_date END'
            . ' WHERE es.is_favorite = 1 OR es.is_kept = 1',
        );
        $this->addSql('ALTER TABLE entry_state DROP is_favorite, DROP is_kept');
        $this->addSql('ALTER TABLE entry_state'
            . ' ADD INDEX ' . self::FAVORITED_INDEX . ' (user_id, favorited_at),'
            . ' ADD INDEX ' . self::KEPT_INDEX . ' (user_id, kept_at)');
    }

    /** @param list<string> $missing */
    private function upSqlite(array $missing): void
    {
        foreach ($missing as $column) {
            $this->addSql(\sprintf('ALTER TABLE entry_state ADD COLUMN %s DATETIME DEFAULT NULL', $column));
        }
        $effectiveDate = '(SELECT e.effective_date FROM entry e WHERE e.id = entry_state.entry_id)';
        $this->addSql(
            'UPDATE entry_state SET'
            . ' favorited_at = CASE WHEN is_favorite = 1 THEN ' . $effectiveDate . ' END,'
            . ' kept_at = CASE WHEN is_kept = 1 THEN ' . $effectiveDate . ' END'
            . ' WHERE is_favorite = 1 OR is_kept = 1',
        );
        $this->addSql('ALTER TABLE entry_state DROP COLUMN is_favorite');
        $this->addSql('ALTER TABLE entry_state DROP COLUMN is_kept');
        $this->addSql('CREATE INDEX ' . self::FAVORITED_INDEX . ' ON entry_state (user_id, favorited_at)');
        $this->addSql('CREATE INDEX ' . self::KEPT_INDEX . ' ON entry_state (user_id, kept_at)');
    }

    private function downMySql(): void
    {
        $this->addSql('ALTER TABLE entry_state ADD is_favorite TINYINT DEFAULT 0 NOT NULL,'
            . ' ADD is_kept TINYINT DEFAULT 0 NOT NULL');
        $this->addSql(
            'UPDATE entry_state SET is_favorite = favorited_at IS NOT NULL, is_kept = kept_at IS NOT NULL'
            . ' WHERE favorited_at IS NOT NULL OR kept_at IS NOT NULL',
        );
        $this->addSql('ALTER TABLE entry_state DROP INDEX ' . self::FAVORITED_INDEX
            . ', DROP INDEX ' . self::KEPT_INDEX
            . ', DROP favorited_at, DROP kept_at,'
            . ' ALTER is_favorite DROP DEFAULT, ALTER is_kept DROP DEFAULT');
    }

    private function downSqlite(): void
    {
        $this->addSql('ALTER TABLE entry_state ADD COLUMN is_favorite BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE entry_state ADD COLUMN is_kept BOOLEAN DEFAULT 0 NOT NULL');
        $this->addSql(
            'UPDATE entry_state SET is_favorite = favorited_at IS NOT NULL, is_kept = kept_at IS NOT NULL'
            . ' WHERE favorited_at IS NOT NULL OR kept_at IS NOT NULL',
        );
        $this->addSql('DROP INDEX ' . self::FAVORITED_INDEX);
        $this->addSql('DROP INDEX ' . self::KEPT_INDEX);
        $this->addSql('ALTER TABLE entry_state DROP COLUMN favorited_at');
        $this->addSql('ALTER TABLE entry_state DROP COLUMN kept_at');
    }

    /** @return list<string> */
    private function columnNames(): array
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );

        return array_map(
            static fn ($column): string => $column->getName(),
            $this->connection->createSchemaManager()->listTableColumns('entry_state'),
        );
    }

    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
