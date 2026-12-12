<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212100000 extends AbstractMigration
{
    private const string TABLE = 'user_summary_settings';

    public function getDescription(): string
    {
        return 'Add the summary settings: the summary connection and the article-summaries switch (#2886).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf($schema->hasTable(self::TABLE), 'The summary settings already exist.');

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->addSql('CREATE TABLE user_summary_settings (enabled TINYINT DEFAULT 1 NOT NULL,'
                . ' connection_id INT DEFAULT NULL, user_id INT NOT NULL,'
                . ' INDEX IDX_124ABB1ADD03F01 (connection_id), PRIMARY KEY (user_id))'
                . ' DEFAULT CHARACTER SET utf8mb4');
            $this->addSql('ALTER TABLE user_summary_settings ADD CONSTRAINT FK_124ABB1ADD03F01'
                . ' FOREIGN KEY (connection_id) REFERENCES user_ai_settings (id) ON DELETE SET NULL');
            $this->addSql('ALTER TABLE user_summary_settings ADD CONSTRAINT FK_124ABB1AA76ED395'
                . ' FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');

            return;
        }
        $this->requireSqlite($platform);
        // INT, not INTEGER: a lone INTEGER primary key is a rowid alias, which Doctrine reads back as auto-increment.
        $this->addSql('CREATE TABLE user_summary_settings (enabled BOOLEAN DEFAULT 1 NOT NULL,'
            . ' connection_id INT DEFAULT NULL, user_id INT NOT NULL, PRIMARY KEY (user_id),'
            . ' CONSTRAINT FK_124ABB1ADD03F01 FOREIGN KEY (connection_id)'
            . ' REFERENCES user_ai_settings (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE,'
            . ' CONSTRAINT FK_124ABB1AA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_124ABB1ADD03F01 ON user_summary_settings (connection_id)');
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$schema->hasTable(self::TABLE), 'The summary settings do not exist.');

        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->addSql('DROP INDEX IDX_124ABB1ADD03F01');
        }
        $this->addSql('DROP TABLE user_summary_settings');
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
