<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Labels keep an order the reader sets (#2640); existing ones start in their old alphabetical order. */
final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Label position, backfilled alphabetically per user (#2640).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        if ($this->isMySql()) {
            $this->addSql('ALTER TABLE label ADD position INT DEFAULT 0 NOT NULL');
            $this->addSql(
                'UPDATE label JOIN (SELECT id, ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY LOWER(name), id) - 1 '
                . 'AS rank_in_user FROM label) ranked ON ranked.id = label.id SET label.position = ranked.rank_in_user',
            );

            return;
        }

        $this->addSql('ALTER TABLE label ADD COLUMN position INTEGER DEFAULT 0 NOT NULL');
        $this->addSql(
            'UPDATE label SET position = (SELECT COUNT(*) FROM label other WHERE other.user_id = label.user_id '
            . 'AND (LOWER(other.name) < LOWER(label.name) '
            . 'OR (LOWER(other.name) = LOWER(label.name) AND other.id < label.id)))',
        );
    }

    public function down(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        $this->addSql('ALTER TABLE label DROP COLUMN position');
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
