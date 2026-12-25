<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** MySQL gets the algorithm by name: a server with old_alter_table=ON would copy the table otherwise. */
final class Version20261228090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store on each rule whether the email digest mails its posts (#3233).';
    }

    public function up(Schema $schema): void
    {
        $this->requireSupportedPlatform();

        if (!$this->hasColumn()) {
            $this->addSql(
                $this->isMySql()
                    ? 'ALTER TABLE rule ADD COLUMN include_in_digest TINYINT DEFAULT 0 NOT NULL, ALGORITHM=INSTANT'
                    : 'ALTER TABLE rule ADD COLUMN include_in_digest BOOLEAN DEFAULT 0 NOT NULL',
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $this->skipIf(!$this->hasColumn(), 'Not applied.');

        $this->addSql('ALTER TABLE rule DROP COLUMN include_in_digest');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    /** Not $schema: reading it makes the executor diff the SQLite inline FKs and rebuild the tables. */
    private function hasColumn(): bool
    {
        return $this->sm->introspectTableByUnquotedName('rule')->hasColumn('include_in_digest');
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
