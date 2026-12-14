<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214100000 extends AbstractMigration
{
    private const string TABLE = 'trending_story';
    private const string USER_INDEX = 'idx_trending_story_user';
    private const string USER_LAST_SEEN_INDEX = 'idx_trending_story_user_last_seen';

    public function getDescription(): string
    {
        return 'Index a reader\'s trending stories by last_seen: they now outlive the week (#2921).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(
            $schema->getTable(self::TABLE)->hasIndex(self::USER_LAST_SEEN_INDEX),
            'The stories are already indexed by last_seen.',
        );

        $this->addSql(\sprintf('CREATE INDEX %s ON %s (user_id, last_seen)', self::USER_LAST_SEEN_INDEX, self::TABLE));
        $this->addSql($this->buildDropIndex(self::USER_INDEX));
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(
            !$schema->getTable(self::TABLE)->hasIndex(self::USER_LAST_SEEN_INDEX),
            'The stories are not indexed by last_seen.',
        );

        $this->addSql(\sprintf('CREATE INDEX %s ON %s (user_id)', self::USER_INDEX, self::TABLE));
        $this->addSql($this->buildDropIndex(self::USER_LAST_SEEN_INDEX));
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing. */
    public function isTransactional(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function buildDropIndex(string $index): string
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            return \sprintf('DROP INDEX %s ON %s', $index, self::TABLE);
        }
        $this->abortIf(
            !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );

        return 'DROP INDEX ' . $index;
    }
}
