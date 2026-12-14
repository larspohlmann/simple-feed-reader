<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use Doctrine\DBAL\Connection;

/** The deterministic MySQL dataset the performance suite explains its queries against (#2755). */
final readonly class PerfDataset
{
    public const int MAIN_USER_ID = 1;

    public static function seed(Connection $connection, \DateTimeImmutable $today): void
    {
        $context = new SeedContext(new BulkInserter($connection), new SeedRandom(), $today);
        foreach (self::areaSeeders() as $seeder) {
            $seeder->seed($context);
        }

        self::refreshStatistics($connection);

        SeedMarker::record($connection, self::buildSourceHash(), $today);
    }

    /**
     * Every scenario's writes are rolled back, but not InnoDB's in-memory row counts, so a reused
     * dataset drifts towards "empty" tables run by run and the plans flip to full scans (#2821).
     */
    public static function refreshStatistics(Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();
        $tables = array_map(
            static fn ($name): string => $name->toSQL($platform),
            $connection->createSchemaManager()->introspectTableNames(),
        );
        $connection->fetchAllAssociative('ANALYZE TABLE ' . implode(', ', $tables));
    }

    /** Changes with any migration or seeder added, removed or edited, so a schema or data change reseeds. */
    public static function buildSourceHash(): string
    {
        $hash = hash_init('sha1');
        foreach (self::listSourcePaths() as $path) {
            hash_update($hash, basename($path) . "\0");
            hash_update_file($hash, $path);
        }

        return hash_final($hash);
    }

    /** @return list<string> */
    private static function listSourcePaths(): array
    {
        $migrations = glob(\dirname(__DIR__, 3) . '/migrations/*.php');
        $seeders = glob(__DIR__ . '/*.php');
        if ($migrations === false || $migrations === [] || $seeders === false) {
            throw new \RuntimeException('No migrations found to hash.');
        }
        $seeders = array_filter($seeders, static fn (string $path): bool => !str_ends_with($path, 'Test.php'));
        $paths = [...$migrations, ...$seeders];
        sort($paths);

        return $paths;
    }

    /** @return list<AreaSeederInterface> in the order their ids are needed */
    private static function areaSeeders(): array
    {
        return [
            new UsersAndFeedsSeeder(),
            new EntriesSeeder(),
            new ReadingStateSeeder(),
            new TagsAndMutesSeeder(),
            new SocialAndHistorySeeder(),
            new ConnectionsSeeder(),
            new CurationSeeder(),
            new TrendingAndStreamSeeder(),
        ];
    }
}
