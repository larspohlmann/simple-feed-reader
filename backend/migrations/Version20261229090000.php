<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tables for EPUB exports and the articles picked for them (#3236).';
    }

    public function up(Schema $schema): void
    {
        $this->requireSupportedPlatform();

        if (!$this->sm->tablesExist(['epub_export'])) {
            $this->isMySql() ? $this->createMySqlExportTable() : $this->createSqliteExportTable();
        }
        if (!$this->sm->tablesExist(['epub_export_article'])) {
            $this->isMySql() ? $this->createMySqlArticleTable() : $this->createSqliteArticleTable();
        }
    }

    public function down(Schema $schema): void
    {
        $this->requireSupportedPlatform();
        $this->addSql('DROP TABLE IF EXISTS epub_export_article');
        $this->addSql('DROP TABLE IF EXISTS epub_export');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    private function createMySqlExportTable(): void
    {
        $this->addSql(
            'CREATE TABLE epub_export (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL,'
            . ' name VARCHAR(160) NOT NULL, filename VARCHAR(190) NOT NULL, status VARCHAR(10) NOT NULL,'
            . ' article_count INT NOT NULL, size_bytes BIGINT DEFAULT NULL, starts INT DEFAULT 0 NOT NULL,'
            . ' created_at DATETIME NOT NULL, INDEX IDX_B264013BA76ED395 (user_id),'
            . ' INDEX idx_epub_export_user (user_id, id), INDEX idx_epub_export_status (status, id),'
            . ' PRIMARY KEY (id), CONSTRAINT FK_B264013BA76ED395 FOREIGN KEY (user_id)'
            . ' REFERENCES app_user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4',
        );
    }

    private function createSqliteExportTable(): void
    {
        $this->addSql(
            'CREATE TABLE epub_export (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL,'
            . ' name VARCHAR(160) NOT NULL, filename VARCHAR(190) NOT NULL, status VARCHAR(10) NOT NULL,'
            . ' article_count INTEGER NOT NULL, size_bytes BIGINT DEFAULT NULL, starts INTEGER DEFAULT 0 NOT NULL,'
            . ' created_at DATETIME NOT NULL, CONSTRAINT FK_B264013BA76ED395 FOREIGN KEY (user_id)'
            . ' REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)',
        );
        $this->addSql('CREATE INDEX IDX_B264013BA76ED395 ON epub_export (user_id)');
        $this->addSql('CREATE INDEX idx_epub_export_user ON epub_export (user_id, id)');
        $this->addSql('CREATE INDEX idx_epub_export_status ON epub_export (status, id)');
    }

    private function createMySqlArticleTable(): void
    {
        $this->addSql(
            'CREATE TABLE epub_export_article (id INT AUTO_INCREMENT NOT NULL, export_id INT NOT NULL,'
            . ' entry_id INT NOT NULL, position INT NOT NULL, is_prepared TINYINT DEFAULT 0 NOT NULL,'
            . ' starts INT DEFAULT 0 NOT NULL, INDEX IDX_F1C0BDBC64CDAF82 (export_id),'
            . ' INDEX IDX_F1C0BDBCBA364942 (entry_id), UNIQUE INDEX uniq_epub_export_article (export_id, entry_id),'
            . ' PRIMARY KEY (id), CONSTRAINT FK_F1C0BDBC64CDAF82 FOREIGN KEY (export_id)'
            . ' REFERENCES epub_export (id) ON DELETE CASCADE, CONSTRAINT FK_F1C0BDBCBA364942'
            . ' FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4',
        );
    }

    private function createSqliteArticleTable(): void
    {
        $this->addSql(
            'CREATE TABLE epub_export_article (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,'
            . ' export_id INTEGER NOT NULL, entry_id INTEGER NOT NULL, position INTEGER NOT NULL,'
            . ' is_prepared BOOLEAN DEFAULT 0 NOT NULL, starts INTEGER DEFAULT 0 NOT NULL,'
            . ' CONSTRAINT FK_F1C0BDBC64CDAF82 FOREIGN KEY (export_id) REFERENCES epub_export (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_F1C0BDBCBA364942'
            . ' FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)',
        );
        $this->addSql('CREATE INDEX IDX_F1C0BDBC64CDAF82 ON epub_export_article (export_id)');
        $this->addSql('CREATE INDEX IDX_F1C0BDBCBA364942 ON epub_export_article (entry_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_epub_export_article ON epub_export_article (export_id, entry_id)');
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
