<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Label positions in Favorites and Kept, copied from the shared one (#3230).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        // MySQL commits the ALTER at once, so a retry after a failed UPDATE finds the columns there.
        if (!$this->sm->introspectTableByUnquotedName('label')->hasColumn('favorites_position')) {
            $this->addSectionColumns();
        }

        $this->addSql('UPDATE label SET favorites_position = position, kept_position = position');
    }

    public function down(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        $this->addSql('ALTER TABLE label DROP COLUMN favorites_position');
        $this->addSql('ALTER TABLE label DROP COLUMN kept_position');
    }

    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    private function addSectionColumns(): void
    {
        if ($this->isMySql()) {
            $this->addSql(
                'ALTER TABLE label ADD favorites_position INT DEFAULT 0 NOT NULL, '
                . 'ADD kept_position INT DEFAULT 0 NOT NULL',
            );

            return;
        }
        $this->addSql('ALTER TABLE label ADD COLUMN favorites_position INTEGER DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE label ADD COLUMN kept_position INTEGER DEFAULT 0 NOT NULL');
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
