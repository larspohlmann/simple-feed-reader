<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Where the images of an HTML digest come from (#3269).';
    }

    public function up(Schema $schema): void
    {
        $this->requireSupportedPlatform();

        if (!$schema->getTable('user_digest_settings')->hasColumn('image_delivery')) {
            $this->addSql(
                'ALTER TABLE user_digest_settings ADD image_delivery VARCHAR(10) DEFAULT \'embedded\' NOT NULL',
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->requireSupportedPlatform();

        if ($schema->getTable('user_digest_settings')->hasColumn('image_delivery')) {
            $this->addSql('ALTER TABLE user_digest_settings DROP COLUMN image_delivery');
        }
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    private function requireSupportedPlatform(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }

    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
