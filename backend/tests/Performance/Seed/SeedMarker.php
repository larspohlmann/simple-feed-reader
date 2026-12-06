<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;

/** The one row saying which generator and schema built the perf dataset, when, and what it held then. */
final readonly class SeedMarker
{
    private const int MAXIMUM_AGE_DAYS = 7;

    public static function isCurrent(
        Connection $connection,
        string $generatorVersion,
        string $migrationsHash,
        \DateTimeImmutable $today,
    ): bool {
        $marker = self::findMarker($connection);
        if ($marker === null) {
            return false;
        }

        $oldestCurrentDay = $today->modify(\sprintf('-%d days', self::MAXIMUM_AGE_DAYS))->format('Y-m-d');

        return $marker['generator_version'] === $generatorVersion
            && $marker['migrations_hash'] === $migrationsHash
            && $marker['seeded_on'] >= $oldestCurrentDay;
    }

    public static function record(
        Connection $connection,
        string $generatorVersion,
        string $migrationsHash,
        \DateTimeImmutable $today,
    ): void {
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS perf_seed_marker (generator_version VARCHAR(20) NOT NULL,'
            . ' migrations_hash CHAR(40) NOT NULL, seeded_on DATE NOT NULL, hidden_states INT NOT NULL,'
            . ' entry_rows INT NOT NULL)',
        );
        $connection->executeStatement('DELETE FROM perf_seed_marker');
        $connection->executeStatement(
            'INSERT INTO perf_seed_marker (generator_version, migrations_hash, seeded_on, hidden_states, entry_rows)'
            . ' SELECT ?, ?, ?,'
            . ' (SELECT COUNT(*) FROM entry_state WHERE user_id = ? AND is_hidden = 1),'
            . ' (SELECT COUNT(*) FROM entry)',
            [$generatorVersion, $migrationsHash, $today->format('Y-m-d'), PerfDataset::MAIN_USER_ID],
        );
    }

    /** The main user's hidden entry_state rows when the dataset was seeded. */
    public static function readSeededHiddenStates(Connection $connection): int
    {
        return self::readCount($connection, 'hidden_states');
    }

    /** The entry rows when the dataset was seeded. */
    public static function readSeededEntries(Connection $connection): int
    {
        return self::readCount($connection, 'entry_rows');
    }

    /** @return array{generator_version: string, migrations_hash: string, seeded_on: string}|null */
    private static function findMarker(Connection $connection): ?array
    {
        try {
            /** @var array{generator_version: string, migrations_hash: string, seeded_on: string}|false $marker */
            $marker = $connection->fetchAssociative(
                'SELECT generator_version, migrations_hash, seeded_on FROM perf_seed_marker',
            );
        } catch (TableNotFoundException) {
            return null;
        }

        return $marker === false ? null : $marker;
    }

    private static function readCount(Connection $connection, string $column): int
    {
        $count = $connection->fetchOne(\sprintf('SELECT %s FROM perf_seed_marker', $column));
        if (!is_numeric($count)) {
            throw new \RuntimeException('The perf dataset carries no seed marker; reseed it.');
        }

        return (int) $count;
    }
}
