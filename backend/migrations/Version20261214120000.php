<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214120000 extends AbstractMigration
{
    private const string TABLE = 'planned_task_run';

    public function getDescription(): string
    {
        return 'Add the record of each planned task\'s last run (#2923).';
    }

    public function up(Schema $schema): void
    {
        // Not $schema: reading it makes the executor diff the SQLite inline FK and rebuild tables.
        $this->skipIf($this->tableExists(), 'The planned task record already exists.');

        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
        $this->addSql('CREATE TABLE planned_task_run (task VARCHAR(48) NOT NULL, driver VARCHAR(16) NOT NULL,'
            . ' started_at DATETIME DEFAULT NULL, finished_at DATETIME DEFAULT NULL,'
            . ' kept_up_at DATETIME DEFAULT NULL, kept_up_millis INT DEFAULT NULL,'
            . ' missed_at DATETIME DEFAULT NULL, miss_reason VARCHAR(24) DEFAULT NULL,'
            . ' misses_since_kept_up INT DEFAULT 0 NOT NULL,'
            . ' failed_at DATETIME DEFAULT NULL, failure_message VARCHAR(500) DEFAULT NULL,'
            . ' PRIMARY KEY (task))' . ($platform instanceof AbstractMySQLPlatform ? ' DEFAULT CHARACTER SET utf8mb4' : ''));
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->tableExists(), 'The planned task record does not exist.');

        $this->addSql('DROP TABLE planned_task_run');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function tableExists(): bool
    {
        return $this->connection->createSchemaManager()->tablesExist([self::TABLE]);
    }
}
