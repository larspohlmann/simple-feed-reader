<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** MySQL gets algorithm and lock by name: with old_alter_table=ON it would copy the largest table and block writes. */
final class Version20261225150000 extends AbstractMigration
{
    private const string INDEX = 'idx_entry_fold_keys';

    private const string COLUMNS = 'id, feed_id, parent_id, canonical_item_id, published_at, url_hash';

    private const string MYSQL_ONLINE = ', ALGORITHM=INPLACE, LOCK=NONE';

    public function getDescription(): string
    {
        return 'Index what the label counts read of an entry, so that MySQL leaves its wide rows alone (#3219).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf($this->hasIndex(), 'Already applied.');

        $this->addSql(
            $this->isMySql()
                ? \sprintf('ALTER TABLE entry ADD INDEX %s (%s)%s', self::INDEX, self::COLUMNS, self::MYSQL_ONLINE)
                : \sprintf('CREATE INDEX %s ON entry (%s)', self::INDEX, self::COLUMNS),
        );
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->hasIndex(), 'Not applied.');

        $this->addSql(
            $this->isMySql()
                ? \sprintf('ALTER TABLE entry DROP INDEX %s%s', self::INDEX, self::MYSQL_ONLINE)
                : \sprintf('DROP INDEX %s', self::INDEX),
        );
    }

    /** MySQL commits each DDL statement, so a transaction would protect nothing there. */
    public function isTransactional(): bool
    {
        return !$this->isMySql();
    }

    /** Not $schema: reading it makes the executor diff the SQLite inline FKs and rebuild the tables. */
    private function hasIndex(): bool
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            \sprintf('No DDL defined for platform %s; only MySQL and SQLite are supported.', $platform::class),
        );

        return $this->sm->introspectTableByUnquotedName('entry')->hasIndex(self::INDEX);
    }

    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
