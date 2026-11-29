<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * An entry names the post it answers, so For you leaves replies out (#2657). No backfill: ingest and timeline
 * refreshes fill it, and For you only looks back a few days (#2660).
 */
final class Version20261129210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Entry reply parent (#2657).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        if ($this->isMySql()) {
            $this->addSql('ALTER TABLE entry ADD reply_parent LONGTEXT DEFAULT NULL');

            return;
        }

        $this->addSql('ALTER TABLE entry ADD COLUMN reply_parent CLOB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        $this->addSql('ALTER TABLE entry DROP COLUMN reply_parent');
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
