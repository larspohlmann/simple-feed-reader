<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212110000 extends AbstractMigration
{
    private const string TABLE = 'article_summary';

    public function getDescription(): string
    {
        return 'Add the saved article summaries, one per reader and article or link (#2886).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf($schema->hasTable(self::TABLE), 'The article summaries already exist.');

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->addSql('CREATE TABLE article_summary (id INT AUTO_INCREMENT NOT NULL, text LONGTEXT NOT NULL,'
                . ' source VARCHAR(10) DEFAULT NULL, model VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL,'
                . ' user_id INT NOT NULL, entry_id INT DEFAULT NULL, shared_link_id INT DEFAULT NULL,'
                . ' INDEX IDX_23FA22D4A76ED395 (user_id), INDEX IDX_23FA22D4BA364942 (entry_id),'
                . ' INDEX IDX_23FA22D48C730EC6 (shared_link_id),'
                . ' UNIQUE INDEX uniq_article_summary_user_entry (user_id, entry_id),'
                . ' UNIQUE INDEX uniq_article_summary_user_link (user_id, shared_link_id), PRIMARY KEY (id))'
                . ' DEFAULT CHARACTER SET utf8mb4');
            $this->addSql('ALTER TABLE article_summary ADD CONSTRAINT FK_23FA22D4A76ED395'
                . ' FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE article_summary ADD CONSTRAINT FK_23FA22D4BA364942'
                . ' FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE article_summary ADD CONSTRAINT FK_23FA22D48C730EC6'
                . ' FOREIGN KEY (shared_link_id) REFERENCES shared_link (id) ON DELETE CASCADE');

            return;
        }
        $this->requireSqlite($platform);
        $this->addSql('CREATE TABLE article_summary (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,'
            . ' text CLOB NOT NULL, source VARCHAR(10) DEFAULT NULL, model VARCHAR(255) DEFAULT NULL,'
            . ' created_at DATETIME NOT NULL, user_id INTEGER NOT NULL, entry_id INTEGER DEFAULT NULL,'
            . ' shared_link_id INTEGER DEFAULT NULL,'
            . ' CONSTRAINT FK_23FA22D4A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE,'
            . ' CONSTRAINT FK_23FA22D4BA364942 FOREIGN KEY (entry_id) REFERENCES entry (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE,'
            . ' CONSTRAINT FK_23FA22D48C730EC6 FOREIGN KEY (shared_link_id) REFERENCES shared_link (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_23FA22D4A76ED395 ON article_summary (user_id)');
        $this->addSql('CREATE INDEX IDX_23FA22D4BA364942 ON article_summary (entry_id)');
        $this->addSql('CREATE INDEX IDX_23FA22D48C730EC6 ON article_summary (shared_link_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_article_summary_user_entry ON article_summary (user_id, entry_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_article_summary_user_link ON article_summary (user_id, shared_link_id)');
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$schema->hasTable(self::TABLE), 'The article summaries do not exist.');

        $this->addSql('DROP TABLE article_summary');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing. */
    public function isTransactional(): bool
    {
        return false;
    }

    private function requireSqlite(object $platform): void
    {
        $this->abortIf(
            !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
