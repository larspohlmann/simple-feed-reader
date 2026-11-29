<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** A label can carry a colour and an icon the reader picks, like a tag (#2646). */
final class Version20261129180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Label colour and icon (#2646).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        if ($this->isMySql()) {
            $this->addSql('ALTER TABLE label ADD color VARCHAR(20) DEFAULT NULL, ADD icon VARCHAR(64) DEFAULT NULL');

            return;
        }

        $this->addSql('ALTER TABLE label ADD COLUMN color VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE label ADD COLUMN icon VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        $this->addSql('ALTER TABLE label DROP COLUMN color');
        $this->addSql('ALTER TABLE label DROP COLUMN icon');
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
