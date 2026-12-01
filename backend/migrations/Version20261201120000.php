<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add entry.article_hash and its index (#2698).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf($this->hasArticleHash($schema), 'entry.article_hash already exists.');
        $this->requireSupportedPlatform($this->connection->getDatabasePlatform());

        $this->addSql('ALTER TABLE entry ADD article_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_entry_article_hash ON entry (article_hash, id)');
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->hasArticleHash($schema), 'entry.article_hash does not exist.');
        $platform = $this->connection->getDatabasePlatform();
        $this->requireSupportedPlatform($platform);

        $this->addSql($platform instanceof AbstractMySQLPlatform
            ? 'DROP INDEX idx_entry_article_hash ON entry'
            : 'DROP INDEX idx_entry_article_hash');
        $this->addSql('ALTER TABLE entry DROP COLUMN article_hash');
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing. */
    public function isTransactional(): bool
    {
        return false;
    }

    private function hasArticleHash(Schema $schema): bool
    {
        return $schema->getTable('entry')->hasColumn('article_hash');
    }

    private function requireSupportedPlatform(AbstractPlatform $platform): void
    {
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
