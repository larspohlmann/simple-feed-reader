<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Repository\DatabasePlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231100000 extends AbstractMigration
{
    private const string TABLE = 'user_reading_settings';
    private const string COLUMN = 'hide_shorts';

    public function getDescription(): string
    {
        return 'Let an account hide YouTube Shorts in every list (#3283).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf($this->hasColumn(), 'Already applied.');

        $this->abortIfUnsupportedPlatform();
        $this->addSql(\sprintf(
            'ALTER TABLE %s ADD COLUMN %s %s DEFAULT 0 NOT NULL',
            self::TABLE,
            self::COLUMN,
            DatabasePlatform::isMySql($this->connection) ? 'TINYINT(1)' : 'BOOLEAN',
        ));
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->hasColumn(), 'Not applied.');

        $this->abortIfUnsupportedPlatform();
        $this->addSql(\sprintf('ALTER TABLE %s DROP COLUMN %s', self::TABLE, self::COLUMN));
    }

    public function isTransactional(): bool
    {
        return false;
    }

    private function hasColumn(): bool
    {
        return $this->sm->introspectTableByUnquotedName(self::TABLE)->hasColumn(self::COLUMN);
    }

    private function abortIfUnsupportedPlatform(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !DatabasePlatform::isMySql($this->connection) && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
