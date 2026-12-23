<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223120000 extends AbstractMigration
{
    private const string TERMS = 'muted_term';
    private const string LINKS = 'muted_term_subscription';
    private const string COLUMN = 'all_feeds';

    public function getDescription(): string
    {
        return 'Let a muted term apply to chosen subscriptions only (#3195).';
    }

    public function up(Schema $schema): void
    {
        $hasColumn = $schema->getTable(self::TERMS)->hasColumn(self::COLUMN);
        $hasLinks = $schema->hasTable(self::LINKS);
        $this->skipIf($hasColumn && $hasLinks, 'Already applied.');

        $platform = $this->connection->getDatabasePlatform();
        $isMySql = $platform instanceof AbstractMySQLPlatform;
        if (!$isMySql) {
            $this->requireSqlite($platform);
        }
        if (!$hasColumn) {
            $this->addSql(\sprintf(
                'ALTER TABLE %s ADD COLUMN %s %s DEFAULT 1 NOT NULL',
                self::TERMS,
                self::COLUMN,
                $isMySql ? 'TINYINT' : 'BOOLEAN',
            ));
        }
        if ($hasLinks) {
            return;
        }
        if ($isMySql) {
            $this->createLinksOnMySql();
        } else {
            $this->createLinksOnSqlite();
        }
    }

    public function down(Schema $schema): void
    {
        $hasColumn = $schema->getTable(self::TERMS)->hasColumn(self::COLUMN);
        $hasLinks = $schema->hasTable(self::LINKS);
        $this->skipIf(!$hasColumn && !$hasLinks, 'Not applied.');

        if ($hasLinks) {
            $this->addSql('DROP TABLE ' . self::LINKS);
        }
        if ($hasColumn) {
            $this->addSql(\sprintf('ALTER TABLE %s DROP COLUMN %s', self::TERMS, self::COLUMN));
        }
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing. */
    public function isTransactional(): bool
    {
        return false;
    }

    private function createLinksOnMySql(): void
    {
        $this->addSql('CREATE TABLE muted_term_subscription (muted_term_id INT NOT NULL,'
            . ' subscription_id INT NOT NULL, INDEX IDX_A70919209DBE3F43 (muted_term_id),'
            . ' INDEX IDX_A70919209A1887DC (subscription_id), PRIMARY KEY (muted_term_id, subscription_id),'
            . ' CONSTRAINT FK_A70919209DBE3F43 FOREIGN KEY (muted_term_id) REFERENCES muted_term (id)'
            . ' ON DELETE CASCADE, CONSTRAINT FK_A70919209A1887DC FOREIGN KEY (subscription_id)'
            . ' REFERENCES subscription (id) ON DELETE CASCADE)'
            . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    private function createLinksOnSqlite(): void
    {
        $this->addSql('CREATE TABLE muted_term_subscription (muted_term_id INTEGER NOT NULL,'
            . ' subscription_id INTEGER NOT NULL, PRIMARY KEY (muted_term_id, subscription_id),'
            . ' CONSTRAINT FK_A70919209DBE3F43 FOREIGN KEY (muted_term_id) REFERENCES muted_term (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE,'
            . ' CONSTRAINT FK_A70919209A1887DC FOREIGN KEY (subscription_id) REFERENCES subscription (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_A70919209DBE3F43 ON muted_term_subscription (muted_term_id)');
        $this->addSql('CREATE INDEX IDX_A70919209A1887DC ON muted_term_subscription (subscription_id)');
    }

    private function requireSqlite(AbstractPlatform $platform): void
    {
        $this->abortIf(
            !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
