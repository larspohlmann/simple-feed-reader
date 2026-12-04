<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A self-thread continuation points at its root entry (#2658).
 */
final class Version20261204120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Entry parent entry (#2658).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        if ($this->isMySql()) {
            $this->addSql('ALTER TABLE entry ADD parent_id INT DEFAULT NULL');
            $this->addSql('CREATE INDEX idx_entry_parent ON entry (parent_id)');
            // Without the checks MySQL adds the key by copying the table; the column holds only NULLs here.
            // Should the ALTER fail, the checks stay off for the rest of that connection, which the failed run then ends.
            $this->addSql('SET foreign_key_checks = 0');
            $this->addSql(
                'ALTER TABLE entry ADD CONSTRAINT fk_entry_parent FOREIGN KEY (parent_id) '
                . 'REFERENCES entry (id) ON DELETE CASCADE',
            );
            $this->addSql('SET foreign_key_checks = 1');

            return;
        }

        $this->addSql(
            // Named: a second unnamed key on entry makes DBAL's comparator rebuild the table in every later migration.
            'ALTER TABLE entry ADD COLUMN parent_id INTEGER DEFAULT NULL CONSTRAINT fk_entry_parent'
            . ' REFERENCES entry (id) ON DELETE CASCADE',
        );
        $this->addSql('CREATE INDEX idx_entry_parent ON entry (parent_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        if ($this->isMySql()) {
            $this->addSql('ALTER TABLE entry DROP FOREIGN KEY fk_entry_parent');
            $this->addSql('DROP INDEX idx_entry_parent ON entry');
            $this->addSql('ALTER TABLE entry DROP COLUMN parent_id');

            return;
        }

        $this->addSql('DROP INDEX idx_entry_parent');
        $this->addSql('ALTER TABLE entry DROP COLUMN parent_id');
    }

    public function isTransactional(): bool
    {
        return !$this->isMySql();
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
