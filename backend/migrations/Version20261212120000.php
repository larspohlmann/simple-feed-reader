<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212120000 extends AbstractMigration
{
    private const string TABLE = 'summary_run';

    public function getDescription(): string
    {
        return 'Add the summary runs and their call-log reference (#2886).';
    }

    public function up(Schema $schema): void
    {
        // Not $schema: reading it makes the executor diff the SQLite inline FK and rebuild the log table.
        $this->skipIf($this->summaryRunTableExists(), 'The summary runs already exist.');

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->upMySql();

            return;
        }
        $this->requireSqlite($platform);
        $this->upSqlite();
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->summaryRunTableExists(), 'The summary runs do not exist.');

        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->addSql('ALTER TABLE recommendation_run_log DROP FOREIGN KEY FK_2505ECAD7E005E88');
            $this->addSql('DROP INDEX idx_recommendation_run_log_summary_run ON recommendation_run_log');
            $this->addSql('ALTER TABLE recommendation_run_log DROP summary_run_id');
            $this->addSql('DROP TABLE summary_run');

            return;
        }
        $this->requireSqlite($platform);
        $this->addSql('DROP INDEX idx_recommendation_run_log_summary_run');
        $this->addSql('ALTER TABLE recommendation_run_log DROP COLUMN summary_run_id');
        $this->addSql('DROP TABLE summary_run');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function upMySql(): void
    {
        $this->addSql('CREATE TABLE summary_run (id INT AUTO_INCREMENT NOT NULL, created_at DATETIME NOT NULL,'
            . ' streamed_chars INT DEFAULT 0 NOT NULL, provider_host VARCHAR(255) DEFAULT NULL,'
            . ' model VARCHAR(255) DEFAULT NULL, prompt_tokens INT DEFAULT 0 NOT NULL,'
            . ' completion_tokens INT DEFAULT 0 NOT NULL, reasoning_tokens INT DEFAULT 0 NOT NULL,'
            . ' cached_tokens INT DEFAULT 0 NOT NULL, cost_nano_credits BIGINT DEFAULT NULL, user_id INT NOT NULL,'
            . ' entry_id INT DEFAULT NULL, shared_link_id INT DEFAULT NULL, INDEX IDX_59551358BA364942 (entry_id),'
            . ' INDEX IDX_595513588C730EC6 (shared_link_id), INDEX idx_summary_run_user (user_id),'
            . ' PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE summary_run ADD CONSTRAINT FK_59551358A76ED395'
            . ' FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE summary_run ADD CONSTRAINT FK_59551358BA364942'
            . ' FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE summary_run ADD CONSTRAINT FK_595513588C730EC6'
            . ' FOREIGN KEY (shared_link_id) REFERENCES shared_link (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE recommendation_run_log ADD summary_run_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE recommendation_run_log ADD CONSTRAINT FK_2505ECAD7E005E88'
            . ' FOREIGN KEY (summary_run_id) REFERENCES summary_run (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX idx_recommendation_run_log_summary_run'
            . ' ON recommendation_run_log (summary_run_id)');
    }

    /** A nullable column is added in place, so recommendation_run_log is not rebuilt. */
    private function upSqlite(): void
    {
        $this->addSql('CREATE TABLE summary_run (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,'
            . ' created_at DATETIME NOT NULL, streamed_chars INTEGER DEFAULT 0 NOT NULL,'
            . ' provider_host VARCHAR(255) DEFAULT NULL, model VARCHAR(255) DEFAULT NULL,'
            . ' prompt_tokens INTEGER DEFAULT 0 NOT NULL, completion_tokens INTEGER DEFAULT 0 NOT NULL,'
            . ' reasoning_tokens INTEGER DEFAULT 0 NOT NULL, cached_tokens INTEGER DEFAULT 0 NOT NULL,'
            . ' cost_nano_credits BIGINT DEFAULT NULL, user_id INTEGER NOT NULL, entry_id INTEGER DEFAULT NULL,'
            . ' shared_link_id INTEGER DEFAULT NULL,'
            . ' CONSTRAINT FK_59551358A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE,'
            . ' CONSTRAINT FK_59551358BA364942 FOREIGN KEY (entry_id) REFERENCES entry (id)'
            . ' ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE,'
            . ' CONSTRAINT FK_595513588C730EC6 FOREIGN KEY (shared_link_id) REFERENCES shared_link (id)'
            . ' ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_59551358BA364942 ON summary_run (entry_id)');
        $this->addSql('CREATE INDEX IDX_595513588C730EC6 ON summary_run (shared_link_id)');
        $this->addSql('CREATE INDEX idx_summary_run_user ON summary_run (user_id)');
        $this->addSql('ALTER TABLE recommendation_run_log ADD COLUMN summary_run_id INTEGER DEFAULT NULL'
            . ' REFERENCES summary_run (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX idx_recommendation_run_log_summary_run'
            . ' ON recommendation_run_log (summary_run_id)');
    }

    private function summaryRunTableExists(): bool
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
