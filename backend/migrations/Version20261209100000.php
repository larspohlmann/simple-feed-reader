<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209100000 extends AbstractMigration
{
    private const string TABLE = 'user_change';

    public function getDescription(): string
    {
        return 'The user_change log every cache reads its readers\' writes from (#2808).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf($schema->hasTable(self::TABLE), 'user_change already exists.');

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
            !$this->connection->createSchemaManager()->tablesExist([self::TABLE]),
            'user_change does not exist.',
        );

        $this->addSql('DROP TABLE ' . self::TABLE);
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing. */
    public function isTransactional(): bool
    {
        return false;
    }

    private function upMySql(): void
    {
        $this->addSql('CREATE TABLE user_change (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(32) NOT NULL,'
            . ' subject_id INT DEFAULT NULL, payload JSON DEFAULT NULL, created_at DATETIME NOT NULL,'
            . ' user_id INT NOT NULL, INDEX IDX_2505E51DA76ED395 (user_id),'
            . ' INDEX idx_user_change_user (user_id, id), INDEX idx_user_change_user_kind (user_id, kind, id),'
            . ' PRIMARY KEY (id),'
            . ' CONSTRAINT FK_2505E51DA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE)'
            . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    private function upSqlite(): void
    {
        $this->addSql('CREATE TABLE user_change (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,'
            . ' kind VARCHAR(32) NOT NULL, subject_id INTEGER DEFAULT NULL, payload CLOB DEFAULT NULL,'
            . ' created_at DATETIME NOT NULL, user_id INTEGER NOT NULL,'
            . ' CONSTRAINT FK_2505E51DA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id)'
            . ' ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_2505E51DA76ED395 ON user_change (user_id)');
        $this->addSql('CREATE INDEX idx_user_change_user ON user_change (user_id, id)');
        $this->addSql('CREATE INDEX idx_user_change_user_kind ON user_change (user_id, kind, id)');
    }

    private function requireSqlite(AbstractPlatform $platform): void
    {
        $this->abortIf(
            !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
