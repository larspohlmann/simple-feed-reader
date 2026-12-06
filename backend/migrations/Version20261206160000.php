<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206160000 extends AbstractMigration
{
    private const string INDEX = 'idx_entry_state_viewed_at';

    public function getDescription(): string
    {
        return 'Index entry_state by viewed_at for the reads per day (#2755).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        $this->addSql(\sprintf('CREATE INDEX %s ON entry_state (viewed_at)', self::INDEX));
    }

    public function down(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        $this->addSql($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? \sprintf('DROP INDEX %s ON entry_state', self::INDEX)
            : \sprintf('DROP INDEX %s', self::INDEX));
    }

    public function isTransactional(): bool
    {
        return false;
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
