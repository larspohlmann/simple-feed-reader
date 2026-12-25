<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** MySQL gets the algorithm by name: a server with old_alter_table=ON would copy the table otherwise. */
final class Version20261227090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store on each label whether the reader set it by hand (#3233).';
    }

    /** Never skips: a skipped version stays unrecorded and runs again once Version20261227120000 dropped rule_id. */
    public function up(Schema $schema): void
    {
        $this->requireSupportedPlatform();

        if (!$this->hasColumn('by_hand')) {
            $this->addSql(
                $this->isMySql()
                    ? 'ALTER TABLE entry_label ADD COLUMN by_hand TINYINT DEFAULT 1 NOT NULL, ALGORITHM=INSTANT'
                    : 'ALTER TABLE entry_label ADD COLUMN by_hand BOOLEAN DEFAULT 1 NOT NULL',
            );
        }
        if ($this->hasColumn('rule_id')) {
            $this->addSql('UPDATE entry_label SET by_hand = 0 WHERE rule_id IS NOT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $this->skipIf(!$this->hasColumn('by_hand'), 'Not applied.');

        $this->addSql('ALTER TABLE entry_label DROP COLUMN by_hand');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    /** Not $schema: reading it makes the executor diff the SQLite inline FKs and rebuild the tables. */
    private function hasColumn(string $name): bool
    {
        return $this->sm->introspectTableByUnquotedName('entry_label')->hasColumn($name);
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
