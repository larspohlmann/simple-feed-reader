<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use Doctrine\DBAL\Connection;

/** The deterministic MySQL dataset the performance suite explains its queries against (#2755). */
final readonly class PerfDataset
{
    /** Bump on any change to what the seeders write, so every checkout reseeds. */
    public const string GENERATOR_VERSION = '2';

    public const int MAIN_USER_ID = 1;

    public static function seed(Connection $connection, \DateTimeImmutable $today): void
    {
        $context = new SeedContext(new BulkInserter($connection), new SeedRandom(), $today);
        foreach (self::areaSeeders() as $seeder) {
            $seeder->seed($context);
        }

        $platform = $connection->getDatabasePlatform();
        $tables = array_map(
            static fn ($name): string => $name->toSQL($platform),
            $connection->createSchemaManager()->introspectTableNames(),
        );
        $connection->fetchAllAssociative('ANALYZE TABLE ' . implode(', ', $tables));

        SeedMarker::record($connection, self::GENERATOR_VERSION, self::buildMigrationsHash(), $today);
    }

    /** Changes with any migration added, removed or edited, so a schema change reseeds. */
    public static function buildMigrationsHash(): string
    {
        $paths = glob(\dirname(__DIR__, 3) . '/migrations/*.php');
        if ($paths === false || $paths === []) {
            throw new \RuntimeException('No migrations found to hash.');
        }
        sort($paths);

        $hash = hash_init('sha1');
        foreach ($paths as $path) {
            hash_update($hash, basename($path) . "\0");
            hash_update_file($hash, $path);
        }

        return hash_final($hash);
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
            new CurationSeeder(),
            new TrendingAndStreamSeeder(),
        ];
    }
}
