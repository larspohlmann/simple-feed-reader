<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * An entry names the post it answers, so For you leaves replies out (#2657). A post already folded into another
 * entry's thread answers the post before it there, or that entry itself when it comes first.
 */
final class Version20261129210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Entry reply parent, backfilled from folded threads (#2657).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        if ($this->isMySql()) {
            $this->addSql('ALTER TABLE entry ADD reply_parent LONGTEXT DEFAULT NULL');
            $this->addSql(
                'UPDATE entry e'
                . ' JOIN thread_post tp ON tp.url = e.url COLLATE utf8mb4_unicode_ci AND tp.entry_id <> e.id'
                . ' JOIN entry root ON root.id = tp.entry_id'
                . ' LEFT JOIN thread_post prev ON prev.entry_id = tp.entry_id AND prev.position = tp.position - 1'
                . ' SET e.reply_parent = COALESCE(prev.url, root.url)'
                . ' WHERE e.reply_parent IS NULL',
            );

            return;
        }

        $this->addSql('ALTER TABLE entry ADD COLUMN reply_parent CLOB DEFAULT NULL');
        $this->addSql(
            'UPDATE entry SET reply_parent = ('
            . 'SELECT COALESCE(prev.url, root.url) FROM thread_post tp'
            . ' JOIN entry root ON root.id = tp.entry_id'
            . ' LEFT JOIN thread_post prev ON prev.entry_id = tp.entry_id AND prev.position = tp.position - 1'
            . ' WHERE tp.url = entry.url AND tp.entry_id <> entry.id ORDER BY tp.id LIMIT 1'
            . ') WHERE reply_parent IS NULL AND url IN (SELECT url FROM thread_post WHERE url IS NOT NULL)',
        );
    }

    public function down(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        $this->addSql('ALTER TABLE entry DROP COLUMN reply_parent');
    }

    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function abortIfUnsupportedPlatform(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );
    }
}
