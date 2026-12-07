<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\EntryParentIndex;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Partial idx_entry_parent on SQLite (#2772).';
    }

    public function up(Schema $schema): void
    {
        if ($this->isMySql()) {
            return;
        }

        foreach (EntryParentIndex::installPartial() as $statement) {
            $this->addSql($statement);
        }
    }

    public function down(Schema $schema): void
    {
        if ($this->isMySql()) {
            return;
        }

        foreach (EntryParentIndex::installFull() as $statement) {
            $this->addSql($statement);
        }
    }

    /** MySQL has no partial indexes and keeps the plain one. Not skipIf(): Doctrine never records a skipped version. */
    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
