<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let a trailing space count in category keys on MySQL (utf8mb4_0900_bin), as in the app identity (#3232).';
    }

    public function up(Schema $schema): void
    {
        if (!$this->assertSupportedPlatform() instanceof AbstractMySQLPlatform) {
            return;
        }

        $this->addSql(
            'ALTER TABLE category CHANGE canonical_key canonical_key VARCHAR(128) NOT NULL COLLATE `utf8mb4_0900_bin`, '
            . "CHANGE scheme scheme VARCHAR(255) DEFAULT '' NOT NULL COLLATE `utf8mb4_0900_bin`",
        );
    }

    public function down(Schema $schema): void
    {
        if (!$this->assertSupportedPlatform() instanceof AbstractMySQLPlatform) {
            return;
        }

        $this->addSql(
            'ALTER TABLE category MODIFY canonical_key VARCHAR(128) NOT NULL, '
            . "MODIFY scheme VARCHAR(255) DEFAULT '' NOT NULL",
        );
    }

    public function isTransactional(): bool
    {
        return false;
    }

    private function assertSupportedPlatform(): AbstractMySQLPlatform|SQLitePlatform
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !($platform instanceof AbstractMySQLPlatform) && !($platform instanceof SQLitePlatform),
            sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );

        /** @var AbstractMySQLPlatform|SQLitePlatform $platform */
        return $platform;
    }
}
