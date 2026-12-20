<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use App\Tests\DbTestCase;
use Doctrine\DBAL\Connection;

final class SeedMarkerTest extends DbTestCase
{
    private const string HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private Connection $connection;

    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        // The marker's CREATE TABLE commits implicitly on MySQL, which would end the test's transaction.
        $this->skipUnlessSqlite();
        $this->connection = $this->entityManager->getConnection();
        $this->today = new \DateTimeImmutable('2026-12-06');
    }

    public function testAMissingTableIsNotCurrent(): void
    {
        self::assertFalse(SeedMarker::isCurrent($this->connection, self::HASH, $this->today));
    }

    public function testARecordedMarkerIsCurrent(): void
    {
        SeedMarker::record($this->connection, self::HASH, $this->today);

        self::assertTrue(SeedMarker::isCurrent($this->connection, self::HASH, $this->today));
    }

    public function testADifferentHashIsNotCurrent(): void
    {
        SeedMarker::record($this->connection, self::HASH, $this->today);

        self::assertFalse(SeedMarker::isCurrent($this->connection, str_repeat('b', 40), $this->today));
    }

    public function testASeedOlderThanSevenDaysIsNotCurrent(): void
    {
        SeedMarker::record($this->connection, self::HASH, $this->today->modify('-8 days'));

        self::assertFalse(SeedMarker::isCurrent($this->connection, self::HASH, $this->today));
    }

    public function testASeedSevenDaysOldIsStillCurrent(): void
    {
        SeedMarker::record($this->connection, self::HASH, $this->today->modify('-7 days'));

        self::assertTrue(SeedMarker::isCurrent($this->connection, self::HASH, $this->today));
    }

    public function testARecordReplacesTheEarlierMarker(): void
    {
        SeedMarker::record($this->connection, self::HASH, $this->today->modify('-30 days'));
        SeedMarker::record($this->connection, self::HASH, $this->today);

        self::assertTrue(SeedMarker::isCurrent($this->connection, self::HASH, $this->today));
    }

    public function testTheMarkerRemembersTheSeededCounts(): void
    {
        $this->insertEntriesWithStates();

        SeedMarker::record($this->connection, self::HASH, $this->today);
        $this->connection->executeStatement('DELETE FROM entry_state');
        $this->connection->executeStatement('DELETE FROM entry');

        self::assertSame(1, SeedMarker::readSeededHiddenStates($this->connection));
        self::assertSame(3, SeedMarker::readSeededEntries($this->connection));
    }

    public function testTheMarkerRemembersTheSeedDateAsUtcMidnight(): void
    {
        $evening = new \DateTimeImmutable('2026-12-06 17:45:00', new \DateTimeZone('UTC'));
        SeedMarker::record($this->connection, self::HASH, $evening);

        self::assertSame(
            '2026-12-06T00:00:00+00:00',
            SeedMarker::readSeededOn($this->connection)->format(\DATE_ATOM),
        );
    }

    public function testAMissingMarkerHasNoSeedDate(): void
    {
        SeedMarker::record($this->connection, self::HASH, $this->today);
        $this->connection->executeStatement('DELETE FROM perf_seed_marker');

        $this->expectException(\RuntimeException::class);

        SeedMarker::readSeededOn($this->connection);
    }

    private function insertEntriesWithStates(): void
    {
        $inserter = new BulkInserter($this->connection);
        $inserter->insertRows(
            'app_user',
            ['id', 'email', 'roles', 'status', 'created_at', 'locale'],
            [
                [PerfDataset::MAIN_USER_ID, 'main@example.test', '[]', 'active', '2026-01-01 00:00:00', 'en'],
                [2, 'other@example.test', '[]', 'active', '2026-01-01 00:00:00', 'en'],
            ],
        );
        $inserter->insertRows(
            'feed',
            ['id', 'url', 'status', 'fetch_interval_minutes', 'consecutive_failures', 'source_format'],
            [[1, 'https://feed.example/rss', 'active', 60, 0, 'xml']],
        );
        $inserter->insertRows(
            'entry',
            ['id', 'guid', 'guid_hash', 'title', 'created_at', 'effective_date', 'feed_id'],
            array_map(
                static fn (int $id): array => [
                    $id,
                    'guid-' . $id,
                    hash('sha256', 'guid-' . $id),
                    'Title',
                    '2026-12-01 00:00:00',
                    '2026-12-01 00:00:00',
                    1,
                ],
                [1, 2, 3],
            ),
            2,
        );
        $inserter->insertRows(
            'entry_state',
            ['user_id', 'entry_id', 'is_hidden', 'favorited_at', 'kept_at', 'is_viewed'],
            [
                [PerfDataset::MAIN_USER_ID, 1, 1, null, null, 0],
                [PerfDataset::MAIN_USER_ID, 2, 0, '2026-12-01 00:00:00', null, 0],
                [2, 3, 1, null, null, 0],
            ],
        );
    }
}
