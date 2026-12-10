<?php

declare(strict_types=1);

use App\Kernel;
use App\Tests\Performance\Seed\PerfDataset;
use App\Tests\Performance\Seed\SeedMarker;
use Doctrine\DBAL\Connection;
use Symfony\Component\Dotenv\Dotenv;

$projectDirectory = dirname(__DIR__, 2);

require $projectDirectory . '/vendor/autoload.php';

(new Dotenv())->bootEnv($projectDirectory . '/.env');

// Below, a stale dataset's database is dropped; only ever the perf suite's own one on MySQL.
$rawDatabaseUrl = $_SERVER['DATABASE_URL'] ?? '';
$databaseUrl = is_string($rawDatabaseUrl) ? $rawDatabaseUrl : '';
$databaseName = ltrim((string) parse_url($databaseUrl, PHP_URL_PATH), '/');
if (
    $_SERVER['APP_ENV'] !== 'test'
    || !str_starts_with($databaseUrl, 'mysql://')
    || !str_starts_with($databaseName, 'feedreader_test_perf')
) {
    fwrite(STDERR, "\ntests/Performance/bootstrap.php runs only with APP_ENV=test against a MySQL"
        . " DATABASE_URL whose dbname starts with feedreader_test_perf; aborting.\n");
    exit(1);
}

$runConsole = static function (string $command) use ($projectDirectory): void {
    passthru(sprintf('php "%s/bin/console" %s --env=test', $projectDirectory, $command), $exitCode);
    if ($exitCode !== 0) {
        fwrite(STDERR, sprintf("\nPerf dataset bootstrap failed (%s, exit=%d); aborting.\n", $command, $exitCode));
        exit(1);
    }
};

// The kernel is shut down and its connection closed before PHPUnit starts, so DAMA opens a clean one of its own.
$withConnection = static function (callable $work): mixed {
    $kernel = new Kernel('test', (bool) $_SERVER['APP_DEBUG']);
    $kernel->boot();
    try {
        $connection = $kernel->getContainer()->get('doctrine')->getConnection();
        if (!$connection instanceof Connection) {
            throw new LogicException('The default Doctrine connection is no DBAL connection.');
        }
        try {
            return $work($connection);
        } finally {
            $connection->close();
        }
    } finally {
        $kernel->shutdown();
    }
};

$today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
$sourceHash = PerfDataset::buildSourceHash();

$runConsole('doctrine:database:create --if-not-exists --quiet');
$isCurrent = $withConnection(static fn (Connection $connection): bool => SeedMarker::isCurrent(
    $connection,
    $sourceHash,
    $today,
));
if ($isCurrent) {
    $withConnection(PerfDataset::refreshStatistics(...));

    return;
}

fwrite(STDERR, "Perf dataset missing or stale; rebuilding it.\n");
$startedAt = hrtime(true);
$runConsole('doctrine:database:drop --force --if-exists --quiet');
$runConsole('doctrine:database:create --quiet');
$runConsole('doctrine:migrations:migrate --no-interaction --quiet');
$withConnection(static function (Connection $connection) use ($today): void {
    PerfDataset::seed($connection, $today);
});
fwrite(STDERR, sprintf("Perf dataset seeded in %.1f s.\n", (hrtime(true) - $startedAt) / 1e9));
