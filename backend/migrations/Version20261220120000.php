<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220120000 extends AbstractMigration
{
    private const string TABLE = 'entry_state';
    private const array MARKS = [
        ['flag' => 'is_favorite', 'date' => 'favorited_at', 'index' => 'idx_entry_state_user_favorited_at'],
        ['flag' => 'is_kept', 'date' => 'kept_at', 'index' => 'idx_entry_state_user_kept_at'],
    ];

    public function getDescription(): string
    {
        return 'Store when an entry was favourited or kept instead of a flag (#3129).';
    }

    public function up(Schema $schema): void
    {
        // Not $schema: reading it makes the executor diff the SQLite inline FKs and rebuild the tables.
        $this->skipIf($this->hasColumn('favorited_at'), 'Already applied.');
        $this->requireSupportedPlatform();

        foreach (self::MARKS as $mark) {
            $this->addSql(\sprintf('ALTER TABLE %s ADD COLUMN %s DATETIME DEFAULT NULL', self::TABLE, $mark['date']));
            $this->addSql(\sprintf(
                'UPDATE %1$s SET %2$s = (SELECT e.effective_date FROM entry e WHERE e.id = %1$s.entry_id)'
                . ' WHERE %3$s = 1',
                self::TABLE,
                $mark['date'],
                $mark['flag'],
            ));
            $this->addSql(\sprintf('ALTER TABLE %s DROP COLUMN %s', self::TABLE, $mark['flag']));
            $this->addSql(\sprintf('CREATE INDEX %s ON %s (user_id, %s)', $mark['index'], self::TABLE, $mark['date']));
        }
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->hasColumn('favorited_at'), 'Not applied.');
        $this->requireSupportedPlatform();

        $isMySql = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        foreach (self::MARKS as $mark) {
            $this->addSql(\sprintf(
                'ALTER TABLE %s ADD COLUMN %s %s',
                self::TABLE,
                $mark['flag'],
                $isMySql ? 'TINYINT DEFAULT 0 NOT NULL' : 'BOOLEAN DEFAULT 0 NOT NULL',
            ));
            $this->addSql(\sprintf(
                'UPDATE %s SET %s = 1 WHERE %s IS NOT NULL',
                self::TABLE,
                $mark['flag'],
                $mark['date'],
            ));
            $this->addSql($isMySql
                ? \sprintf('DROP INDEX %s ON %s', $mark['index'], self::TABLE)
                : \sprintf('DROP INDEX %s', $mark['index']));
            $this->addSql(\sprintf('ALTER TABLE %s DROP COLUMN %s', self::TABLE, $mark['date']));
        }
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function hasColumn(string $column): bool
    {
        return $this->connection->createSchemaManager()->introspectTable(self::TABLE)->hasColumn($column);
    }

    private function requireSupportedPlatform(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
