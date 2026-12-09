<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'List cache store choice replaces the on/off switch (#2808).';
    }

    public function up(Schema $schema): void
    {
        $this->assertSupportedPlatform();
        $this->addSql("ALTER TABLE instance_setting ADD list_cache_store VARCHAR(16) DEFAULT 'redis' NOT NULL");
        $this->addSql("UPDATE instance_setting SET list_cache_store = 'off' WHERE list_cache_enabled = 0");
        $this->addSql('ALTER TABLE instance_setting DROP list_cache_enabled');
    }

    public function down(Schema $schema): void
    {
        $this->assertSupportedPlatform();
        $type = $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? 'BOOLEAN' : 'TINYINT(1)';
        $this->addSql(\sprintf('ALTER TABLE instance_setting ADD list_cache_enabled %s DEFAULT 1 NOT NULL', $type));
        $this->addSql("UPDATE instance_setting SET list_cache_enabled = 0 WHERE list_cache_store = 'off'");
        $this->addSql('ALTER TABLE instance_setting DROP list_cache_store');
    }

    private function assertSupportedPlatform(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !($platform instanceof AbstractMySQLPlatform) && !($platform instanceof SQLitePlatform),
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
