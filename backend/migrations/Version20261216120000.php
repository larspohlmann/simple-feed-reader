<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216120000 extends AbstractMigration
{
    private const string TABLE = 'opened_page';

    public function getDescription(): string
    {
        return 'Add the pages a user opened by address, and the summaries and summary runs of them (#2999).';
    }

    public function up(Schema $schema): void
    {
        // Not $schema: reading it makes the executor diff the SQLite inline FKs and rebuild the tables.
        $this->skipIf($this->tableExists(), 'The opened pages already exist.');

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->upMySql();
        } else {
            $this->requireSqlite($platform);
            $this->upSqlite();
        }
        $this->addSql('CREATE INDEX IDX_23FA22D42838DAD6 ON article_summary (opened_page_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_article_summary_user_page ON article_summary (user_id, opened_page_id)');
        $this->addSql('CREATE INDEX IDX_595513582838DAD6 ON summary_run (opened_page_id)');
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->tableExists(), 'The opened pages do not exist.');

        $this->addSql('DELETE FROM article_summary WHERE opened_page_id IS NOT NULL');
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->addSql('ALTER TABLE article_summary DROP FOREIGN KEY FK_23FA22D42838DAD6');
            $this->addSql('ALTER TABLE summary_run DROP FOREIGN KEY FK_595513582838DAD6');
            $this->addSql('DROP INDEX uniq_article_summary_user_page ON article_summary');
            $this->addSql('DROP INDEX IDX_23FA22D42838DAD6 ON article_summary');
            $this->addSql('DROP INDEX IDX_595513582838DAD6 ON summary_run');
        } else {
            $this->requireSqlite($platform);
            $this->addSql('DROP INDEX uniq_article_summary_user_page');
            $this->addSql('DROP INDEX IDX_23FA22D42838DAD6');
            $this->addSql('DROP INDEX IDX_595513582838DAD6');
        }
        $this->addSql('ALTER TABLE article_summary DROP COLUMN opened_page_id');
        $this->addSql('ALTER TABLE summary_run DROP COLUMN opened_page_id');
        $this->addSql('DROP TABLE opened_page');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function upMySql(): void
    {
        $this->addSql('CREATE TABLE opened_page (id INT AUTO_INCREMENT NOT NULL, url VARCHAR(2048) NOT NULL,'
            . ' url_hash VARCHAR(64) NOT NULL, title VARCHAR(500) NOT NULL, language VARCHAR(2) DEFAULT NULL,'
            . ' opened_at DATETIME NOT NULL, user_id INT NOT NULL, INDEX IDX_48913FC0A76ED395 (user_id),'
            . ' INDEX idx_opened_page_opened_at (opened_at),'
            . ' UNIQUE INDEX uniq_opened_page_user_url_hash (user_id, url_hash), PRIMARY KEY (id))'
            . ' DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE opened_page ADD CONSTRAINT FK_48913FC0A76ED395'
            . ' FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE article_summary ADD opened_page_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE article_summary ADD CONSTRAINT FK_23FA22D42838DAD6'
            . ' FOREIGN KEY (opened_page_id) REFERENCES opened_page (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE summary_run ADD opened_page_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE summary_run ADD CONSTRAINT FK_595513582838DAD6'
            . ' FOREIGN KEY (opened_page_id) REFERENCES opened_page (id) ON DELETE SET NULL');
    }

    /** A nullable column is added in place, so neither table is rebuilt. */
    private function upSqlite(): void
    {
        $this->addSql('CREATE TABLE opened_page (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,'
            . ' url VARCHAR(2048) NOT NULL, url_hash VARCHAR(64) NOT NULL, title VARCHAR(500) NOT NULL,'
            . ' language VARCHAR(2) DEFAULT NULL, opened_at DATETIME NOT NULL, user_id INTEGER NOT NULL,'
            . ' CONSTRAINT FK_48913FC0A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_48913FC0A76ED395 ON opened_page (user_id)');
        $this->addSql('CREATE INDEX idx_opened_page_opened_at ON opened_page (opened_at)');
        $this->addSql('CREATE UNIQUE INDEX uniq_opened_page_user_url_hash ON opened_page (user_id, url_hash)');
        $this->addSql('ALTER TABLE article_summary ADD COLUMN opened_page_id INTEGER DEFAULT NULL'
            . ' REFERENCES opened_page (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE summary_run ADD COLUMN opened_page_id INTEGER DEFAULT NULL'
            . ' REFERENCES opened_page (id) ON DELETE SET NULL');
    }

    private function tableExists(): bool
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
