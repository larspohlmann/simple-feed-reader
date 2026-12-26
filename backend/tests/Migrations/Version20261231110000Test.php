<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\SkipMigration;
use DoctrineMigrations\Version20261231110000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261231110000Test extends TestCase
{
    private const array SHORTS = [
        'https://www.youtube.com/shorts/dQw4w9WgXcQ',
        'https://youtube.com/shorts/dQw4w9WgXcQ/',
        'http://m.youtube.com/shorts/dQw4w9WgXcQ?feature=share',
    ];
    private const array OTHERS = [
        'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'https://www.youtube.com/shorts/',
        'https://example.com/?to=https://www.youtube.com/shorts/dQw4w9WgXcQ',
        null,
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        // Migration classes are deliberately excluded from Composer's autoloader (doctrine_migrations.yaml).
        require_once \dirname(__DIR__, 2) . '/migrations/Version20261231110000.php';
        $this->connection = $this->openSeededDatabase();
    }

    public function testUpMarksStoredShortsOnly(): void
    {
        $this->migrateUp($this->connection);

        $this->assertShortsMarked($this->connection);
    }

    public function testUpLooksForShortsInYouTubeFeedsOnly(): void
    {
        $this->connection->insert('feed', ['id' => 2, 'url' => 'https://planet.example/feed.xml']);
        $this->connection->insert('entry', [
            'feed_id' => 2,
            'url' => self::SHORTS[0],
            'effective_date' => '2026-12-01 10:00:00',
        ]);

        $this->migrateUp($this->connection);

        $this->assertShortsMarked($this->connection);
        self::assertSame(
            [0],
            $this->connection->fetchFirstColumn('SELECT traits FROM entry WHERE feed_id = 2'),
        );
    }

    public function testUpAddsTheTraitsToTheCountIndex(): void
    {
        $this->migrateUp($this->connection);

        $this->assertIndexCarriesTheTraits($this->connection);
    }

    public function testUpSkipsWhenAlreadyApplied(): void
    {
        $this->migrateUp($this->connection);

        $this->expectException(SkipMigration::class);

        $this->buildMigration($this->connection)->up(new Schema());
    }

    public function testDownRestoresTheOldTable(): void
    {
        $schemaBefore = $this->readSchema();
        $this->migrateUp($this->connection);

        $migration = $this->buildMigration($this->connection);
        $migration->down(new Schema());
        $this->execute($this->connection, $migration);

        self::assertSame($schemaBefore, $this->readSchema());
    }

    public function testDownSkipsWhenNotApplied(): void
    {
        $this->expectException(SkipMigration::class);

        $this->buildMigration($this->connection)->down(new Schema());
    }

    public function testUpFinishesARunBrokenOffAfterAnyStatement(): void
    {
        $planned = $this->buildMigration($this->connection);
        $planned->up(new Schema());
        $statementCount = \count($planned->getSql());

        for ($done = 1; $done < $statementCount; $done++) {
            $connection = $this->openSeededDatabase();
            $broken = $this->buildMigration($connection);
            $broken->up(new Schema());
            foreach (\array_slice($broken->getSql(), 0, $done) as $query) {
                $connection->executeStatement($query->getStatement());
            }

            $this->migrateUp($connection);

            $this->assertShortsMarked($connection);
            $this->assertIndexCarriesTheTraits($connection);
        }
    }

    private function assertShortsMarked(Connection $connection): void
    {
        self::assertSame(
            self::SHORTS,
            $connection->fetchFirstColumn('SELECT url FROM entry WHERE traits = 1 ORDER BY id'),
        );
    }

    private function assertIndexCarriesTheTraits(Connection $connection): void
    {
        self::assertSame(
            ['feed_id', 'parent_id', 'effective_date', 'canonical_item_id', 'traits'],
            $connection->fetchFirstColumn("SELECT name FROM pragma_index_info('idx_entry_feed_root') ORDER BY seqno"),
        );
    }

    private function openSeededDatabase(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE feed (id INTEGER PRIMARY KEY NOT NULL, url VARCHAR(500) NOT NULL)');
        $connection->insert('feed', ['id' => 1, 'url' => 'https://www.youtube.com/feeds/videos.xml?channel_id=UC1']);
        $connection->executeStatement(
            'CREATE TABLE entry (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, feed_id INTEGER NOT NULL,'
            . ' url VARCHAR(2048) DEFAULT NULL, parent_id INTEGER DEFAULT NULL, effective_date DATETIME NOT NULL,'
            . ' canonical_item_id INTEGER DEFAULT NULL)',
        );
        $connection->executeStatement(
            'CREATE INDEX idx_entry_feed_root ON entry (feed_id, parent_id, effective_date, canonical_item_id)',
        );
        foreach ([...self::SHORTS, ...self::OTHERS] as $url) {
            $connection->insert('entry', ['feed_id' => 1, 'url' => $url, 'effective_date' => '2026-12-01 10:00:00']);
        }

        return $connection;
    }

    private function migrateUp(Connection $connection): void
    {
        $migration = $this->buildMigration($connection);
        $migration->up(new Schema());
        $this->execute($connection, $migration);
    }

    private function buildMigration(Connection $connection): Version20261231110000
    {
        return new Version20261231110000($connection, new NullLogger());
    }

    private function execute(Connection $connection, Version20261231110000 $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }

    /** @return array<mixed> definition by table or index name */
    private function readSchema(): array
    {
        return $this->connection->fetchAllKeyValue(
            'SELECT name, sql FROM sqlite_master WHERE sql IS NOT NULL ORDER BY name',
        );
    }
}
