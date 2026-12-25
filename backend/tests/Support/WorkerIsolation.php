<?php

declare(strict_types=1);

namespace App\Tests\Support;

use function array_diff;
use function explode;
use function implode;
use function putenv;
use function strstr;

/**
 * Keeps test runs that share a checkout out of each other's state: parallel workers (Infection, ParaTest: one
 * TEST_TOKEN each) and runs on different database engines.
 */
final readonly class WorkerIsolation
{
    public static function applyToEnvironment(): void
    {
        $workerToken = self::read('TEST_TOKEN');
        $databaseUrl = self::read('DATABASE_URL');
        $engine = strstr($databaseUrl, ':', true);

        self::isolate('DATABASE_URL', WorkerDatabaseUrl::forWorker($databaseUrl, $workerToken));

        // The rate limiter keeps its windows in the cache pools. The directory, not prefix_seed: pool namespaces are
        // fixed when the one shared container is compiled.
        self::isolate('CACHE_DIRECTORY', self::read('CACHE_DIRECTORY') . '-' . $engine . $workerToken);
    }

    /**
     * A console child re-runs Dotenv, which overwrites every name in SYMFONY_DOTENV_VARS; dropping the name keeps the
     * worker's value.
     */
    private static function isolate(string $name, string $value): void
    {
        self::write($name, $value);

        $dotenvVariables = explode(',', self::read('SYMFONY_DOTENV_VARS'));
        self::write('SYMFONY_DOTENV_VARS', implode(',', array_diff($dotenvVariables, [$name])));
    }

    private static function read(string $name): string
    {
        $value = $_SERVER[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * Symfony reads configuration from $_SERVER/$_ENV, but the console commands
     * the bootstrap shells out to are child processes that read the real
     * environment, so a value has to reach all three.
     */
    private static function write(string $name, string $value): void
    {
        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
        putenv($name . '=' . $value);
    }
}
