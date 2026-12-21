<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\EntryStateMarkIndexes;
use App\Repository\PlannerStatisticsRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class EntryStateMarkIndexesTest extends TestCase
{
    private const string FAVORITED_INDEX = 'idx_entry_state_user_favorited_at';
    private const string KEPT_INDEX = 'idx_entry_state_user_kept_at';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE entry_state (entry_id INTEGER NOT NULL, user_id INTEGER NOT NULL,'
            . ' favorited_at DATETIME DEFAULT NULL, kept_at DATETIME DEFAULT NULL, viewed_at DATETIME DEFAULT NULL,'
            . ' PRIMARY KEY (entry_id, user_id))',
        );
        foreach ([self::FAVORITED_INDEX => 'favorited_at', self::KEPT_INDEX => 'kept_at'] as $index => $column) {
            $this->connection->executeStatement(
                \sprintf('CREATE INDEX %s ON entry_state (user_id, %s)', $index, $column),
            );
        }
        $this->connection->executeStatement(
            'WITH RECURSIVE counter(value) AS'
            . ' (SELECT 1 UNION ALL SELECT value + 1 FROM counter WHERE value < 4000)'
            . ' INSERT INTO entry_state (entry_id, user_id, favorited_at, kept_at, viewed_at)'
            . " SELECT value, 1 + value % 2, CASE WHEN value % 50 = 0 THEN datetime(value, 'unixepoch') END,"
            . " CASE WHEN value % 3 = 1 THEN datetime(value, 'unixepoch') END, datetime(value, 'unixepoch')"
            . ' FROM counter',
        );
        $this->analyze();
    }

    public function testInstallPartialLeavesOnlyMarkedStatesInTheIndexes(): void
    {
        $this->execute(EntryStateMarkIndexes::installPartial());

        self::assertSame(
            'CREATE INDEX ' . self::FAVORITED_INDEX . ' ON entry_state (user_id, favorited_at)'
            . ' WHERE favorited_at IS NOT NULL',
            $this->readIndexSql(self::FAVORITED_INDEX),
        );
        self::assertSame(
            'CREATE INDEX ' . self::KEPT_INDEX . ' ON entry_state (user_id, kept_at) WHERE kept_at IS NOT NULL',
            $this->readIndexSql(self::KEPT_INDEX),
        );
    }

    public function testKeptHistoryIsPlannedFromTheKeptIndex(): void
    {
        $this->execute(EntryStateMarkIndexes::installPartial());
        $this->analyze();

        $plan = $this->explain(
            'SELECT entry_id FROM entry_state WHERE user_id = 1 AND kept_at IS NOT NULL AND favorited_at IS NULL'
            . ' ORDER BY kept_at DESC LIMIT 50',
        );

        self::assertStringNotContainsString(self::FAVORITED_INDEX, $plan);
        self::assertStringContainsString(self::KEPT_INDEX, $plan);
    }

    public function testUnmarkedStatesArePlannedWithoutTheMarkIndexes(): void
    {
        $this->execute(EntryStateMarkIndexes::installPartial());
        $this->analyze();

        $plan = $this->explain(
            'SELECT entry_id FROM entry_state WHERE user_id = 1 AND favorited_at IS NULL AND kept_at IS NULL'
            . ' ORDER BY viewed_at DESC LIMIT 50',
        );

        self::assertStringNotContainsString(self::FAVORITED_INDEX, $plan);
        self::assertStringNotContainsString(self::KEPT_INDEX, $plan);
    }

    public function testFavoritesStillUseTheFavoritedIndex(): void
    {
        $this->execute(EntryStateMarkIndexes::installPartial());
        $this->analyze();

        self::assertStringContainsString(
            self::FAVORITED_INDEX,
            $this->explain(
                'SELECT entry_id FROM entry_state WHERE user_id = 1 AND favorited_at IS NOT NULL'
                . ' ORDER BY favorited_at DESC LIMIT 50',
            ),
        );
    }

    /** As the app samples: with the plain indexes, these statistics rate them selective for unmarked states. */
    private function analyze(): void
    {
        new PlannerStatisticsRepository($this->connection)->refresh();
    }

    /** @param list<string> $statements */
    private function execute(array $statements): void
    {
        foreach ($statements as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    private function readIndexSql(string $index): mixed
    {
        return $this->connection->fetchOne('SELECT sql FROM sqlite_master WHERE name = ?', [$index]);
    }

    private function explain(string $query): string
    {
        $steps = $this->connection->fetchAllAssociative('EXPLAIN QUERY PLAN ' . $query);

        return implode("\n", array_filter(array_column($steps, 'detail'), is_string(...)));
    }
}
