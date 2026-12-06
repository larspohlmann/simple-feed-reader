<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206160000 extends AbstractMigration
{
    private const array COLUMNS_BY_INDEX = [
        'idx_entry_state_viewed_at' => 'viewed_at',
        'idx_entry_state_user_viewed' => 'user_id, is_viewed, viewed_at',
    ];

    public function getDescription(): string
    {
        return 'Index entry_state for the reads per day and for one user\'s viewed entries (#2755).';
    }

    public function up(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        foreach (self::COLUMNS_BY_INDEX as $index => $columns) {
            $this->addSql(\sprintf('CREATE INDEX %s ON entry_state (%s)', $index, $columns));
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIfUnsupportedPlatform();

        $isMySql = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        foreach (array_keys(self::COLUMNS_BY_INDEX) as $index) {
            $this->addSql($isMySql ? \sprintf('DROP INDEX %s ON entry_state', $index) : \sprintf('DROP INDEX %s', $index));
        }
    }

    public function isTransactional(): bool
    {
        return false;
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
