<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206150000 extends AbstractMigration
{
    private const string COVERING_COLUMNS = 'feed_id, created_at, id, parent_id';

    private const string PREVIOUS_COLUMNS = 'feed_id, created_at, id';

    public function getDescription(): string
    {
        return 'idx_entry_feed_created covers parent_id, so the per-day arrival counts read the index only (#2755).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        $this->redefineIndex(self::COVERING_COLUMNS);
    }

    public function down(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        $this->redefineIndex(self::PREVIOUS_COLUMNS);
    }

    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    private function redefineIndex(string $columns): void
    {
        if ($this->isMySql()) {
            $this->addSql(
                'ALTER TABLE entry DROP INDEX idx_entry_feed_created, ADD INDEX idx_entry_feed_created (' . $columns . ')',
            );

            return;
        }

        $this->addSql('DROP INDEX idx_entry_feed_created');
        $this->addSql('CREATE INDEX idx_entry_feed_created ON entry (' . $columns . ')');
    }

    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function abortIfUnsupportedPlatform(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
