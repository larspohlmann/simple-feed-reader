<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\SkipMigration;
use DoctrineMigrations\Version20261226090000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261226090000Test extends TestCase
{
    private const string INDEX = 'idx_entry_fold_keys';

    private const string WITHOUT_DATE = 'CREATE INDEX idx_entry_fold_keys ON entry'
        . ' (id, feed_id, parent_id, canonical_item_id, published_at, url_hash)';

    private const string WITH_DATE = 'CREATE INDEX idx_entry_fold_keys ON entry'
        . ' (id, feed_id, parent_id, canonical_item_id, published_at, url_hash, effective_date)';

    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261226090000.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE entry (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, feed_id INTEGER NOT NULL,'
            . ' parent_id INTEGER DEFAULT NULL, canonical_item_id INTEGER DEFAULT NULL,'
            . ' published_at DATETIME DEFAULT NULL, url_hash VARCHAR(64) DEFAULT NULL, effective_date DATETIME NOT NULL)',
        );
        $this->connection->executeStatement(self::WITHOUT_DATE);
    }

    public function testUpAppendsTheDateAndDownTakesItOff(): void
    {
        $this->migrate('up');
        self::assertSame(self::WITH_DATE, $this->readIndexSql());

        $this->migrate('down');
        self::assertSame(self::WITHOUT_DATE, $this->readIndexSql());

        $this->migrate('up');
        self::assertSame(self::WITH_DATE, $this->readIndexSql());
    }

    public function testUpFinishesARunThatBrokeOffWithoutTheIndex(): void
    {
        $this->connection->executeStatement('DROP INDEX ' . self::INDEX);

        $this->migrate('up');

        self::assertSame(self::WITH_DATE, $this->readIndexSql());
    }

    public function testUpSkipsWhenAlreadyApplied(): void
    {
        $this->migrate('up');

        $this->expectException(SkipMigration::class);

        $this->migrate('up');
    }

    public function testDownSkipsWhenNotApplied(): void
    {
        $this->expectException(SkipMigration::class);

        $this->migrate('down');
    }

    /** @param 'up'|'down' $direction */
    private function migrate(string $direction): void
    {
        $migration = new Version20261226090000($this->connection, new NullLogger());
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }

    private function readIndexSql(): mixed
    {
        return $this->connection->fetchOne('SELECT sql FROM sqlite_master WHERE name = ?', [self::INDEX]);
    }
}
