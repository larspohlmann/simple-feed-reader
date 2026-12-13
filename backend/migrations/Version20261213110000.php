<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213110000 extends AbstractMigration
{
    private const string TABLE = 'trending_snapshot';
    private const string TICKED_AT = 'ticked_at';

    public function getDescription(): string
    {
        return 'Record the day tick on the Trending snapshot apart from the full build (#2906).';
    }

    public function up(Schema $schema): void
    {
        // Not $schema: reading it makes the executor diff the SQLite inline FK and rebuild tables.
        $this->skipIf($this->tickColumnExists(), 'The snapshot already records the tick.');

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->addSql('ALTER TABLE trending_snapshot ADD ticked_at DATETIME DEFAULT NULL,'
                . ' ADD tick_duration_ms INT DEFAULT NULL');

            return;
        }
        $this->requireSqlite($platform);
        $this->addSql('ALTER TABLE trending_snapshot ADD COLUMN ticked_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE trending_snapshot ADD COLUMN tick_duration_ms INTEGER DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->tickColumnExists(), 'The snapshot does not record the tick.');

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->addSql('ALTER TABLE trending_snapshot DROP ticked_at, DROP tick_duration_ms');

            return;
        }
        $this->requireSqlite($platform);
        $this->addSql('ALTER TABLE trending_snapshot DROP COLUMN ticked_at');
        $this->addSql('ALTER TABLE trending_snapshot DROP COLUMN tick_duration_ms');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function tickColumnExists(): bool
    {
        return $this->connection->createSchemaManager()
            ->introspectTableByUnquotedName(self::TABLE)
            ->hasColumn(self::TICKED_AT);
    }

    private function requireSqlite(object $platform): void
    {
        $this->abortIf(
            !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
