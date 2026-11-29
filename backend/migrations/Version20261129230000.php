<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129230000 extends AbstractMigration
{
    private const string TERMS = 'muted_term';
    private const string ENTRIES = 'muted_entry';

    public function getDescription(): string
    {
        return 'Add muted_term and the muted_entry rows it produces (#2649).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf($schema->hasTable(self::TERMS), 'muted_term already exists.');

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
        $this->skipIf(
            !$this->connection->createSchemaManager()->tablesExist([self::TERMS]),
            'muted_term does not exist.',
        );

        $this->addSql('DROP TABLE ' . self::ENTRIES);
        $this->addSql('DROP TABLE ' . self::TERMS);
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing. */
    public function isTransactional(): bool
    {
        return false;
    }

    private function upMySql(): void
    {
        $this->addSql('CREATE TABLE muted_term (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(16) NOT NULL,'
            . ' term VARCHAR(100) NOT NULL, normalized_term VARCHAR(255) NOT NULL COLLATE `utf8mb4_0900_bin`,'
            . ' created_at DATETIME NOT NULL, matched_up_to_entry_id INT DEFAULT 0 NOT NULL,'
            . ' backfill_ceiling_entry_id INT DEFAULT 0 NOT NULL, user_id INT NOT NULL,'
            . ' INDEX idx_muted_term_user (user_id),'
            . ' UNIQUE INDEX uniq_muted_term_user_kind_term (user_id, kind, normalized_term), PRIMARY KEY (id),'
            . ' CONSTRAINT FK_215EB0C3A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE)'
            . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE muted_entry (muted_at DATETIME NOT NULL, user_id INT NOT NULL,'
            . ' entry_id INT NOT NULL, muted_term_id INT NOT NULL,'
            . ' INDEX IDX_BAC1A0B0A76ED395 (user_id), INDEX idx_muted_entry_entry (entry_id),'
            . ' INDEX idx_muted_entry_term (muted_term_id), PRIMARY KEY (user_id, entry_id),'
            . ' CONSTRAINT FK_BAC1A0B0A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE,'
            . ' CONSTRAINT FK_BAC1A0B0BA364942 FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE CASCADE,'
            . ' CONSTRAINT FK_BAC1A0B09DBE3F43 FOREIGN KEY (muted_term_id) REFERENCES muted_term (id)'
            . ' ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    private function upSqlite(): void
    {
        $this->addSql('CREATE TABLE muted_term (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,'
            . ' kind VARCHAR(16) NOT NULL, term VARCHAR(100) NOT NULL, normalized_term VARCHAR(255) NOT NULL,'
            . ' created_at DATETIME NOT NULL, matched_up_to_entry_id INTEGER DEFAULT 0 NOT NULL,'
            . ' backfill_ceiling_entry_id INTEGER DEFAULT 0 NOT NULL, user_id INTEGER NOT NULL,'
            . ' CONSTRAINT FK_215EB0C3A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_muted_term_user ON muted_term (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_muted_term_user_kind_term'
            . ' ON muted_term (user_id, kind, normalized_term)');
        $this->addSql('CREATE TABLE muted_entry (muted_at DATETIME NOT NULL, user_id INTEGER NOT NULL,'
            . ' entry_id INTEGER NOT NULL, muted_term_id INTEGER NOT NULL, PRIMARY KEY (user_id, entry_id),'
            . ' CONSTRAINT FK_BAC1A0B0A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE,'
            . ' CONSTRAINT FK_BAC1A0B0BA364942 FOREIGN KEY (entry_id) REFERENCES entry (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE,'
            . ' CONSTRAINT FK_BAC1A0B09DBE3F43 FOREIGN KEY (muted_term_id) REFERENCES muted_term (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_BAC1A0B0A76ED395 ON muted_entry (user_id)');
        $this->addSql('CREATE INDEX idx_muted_entry_entry ON muted_entry (entry_id)');
        $this->addSql('CREATE INDEX idx_muted_entry_term ON muted_entry (muted_term_id)');
    }

    private function requireSqlite(AbstractPlatform $platform): void
    {
        $this->abortIf(
            !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
