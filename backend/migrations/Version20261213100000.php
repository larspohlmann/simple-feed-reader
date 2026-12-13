<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213100000 extends AbstractMigration
{
    private const string TABLE = 'trending_entry_analysis';

    public function getDescription(): string
    {
        return 'Add the headline analysis store every reader\'s Trending build shares (#2906).';
    }

    public function up(Schema $schema): void
    {
        // Not $schema: reading it makes the executor diff the SQLite inline FK and rebuild tables.
        $this->skipIf($this->analysisTableExists(), 'The headline analysis store already exists.');

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->addSql('CREATE TABLE trending_entry_analysis (entry_id INT NOT NULL,'
                . ' input_hash VARCHAR(32) NOT NULL, payload LONGTEXT NOT NULL, analysed_at DATETIME NOT NULL,'
                . ' PRIMARY KEY (entry_id)) DEFAULT CHARACTER SET utf8mb4');
            $this->addSql('ALTER TABLE trending_entry_analysis ADD CONSTRAINT FK_67AA9499BA364942'
                . ' FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE');

            return;
        }
        $this->requireSqlite($platform);
        // INT, not INTEGER: a lone INTEGER primary key becomes the rowid alias, which the mapping does not describe.
        $this->addSql('CREATE TABLE trending_entry_analysis (entry_id INT NOT NULL,'
            . ' input_hash VARCHAR(32) NOT NULL, payload CLOB NOT NULL, analysed_at DATETIME NOT NULL,'
            . ' PRIMARY KEY (entry_id),'
            . ' CONSTRAINT FK_67AA9499BA364942 FOREIGN KEY (entry_id) REFERENCES entry (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->analysisTableExists(), 'The headline analysis store does not exist.');

        $this->addSql('DROP TABLE trending_entry_analysis');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function analysisTableExists(): bool
    {
        return $this->connection->createSchemaManager()->tablesExist([self::TABLE]);
    }

    private function requireSqlite(object $platform): void
    {
        $this->abortIf(
            !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
