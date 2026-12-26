<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/**
 * A Valkey container for one run, when REDIS_URL names no server: without one the Redis tests skip, and the map would
 * lack them. Never the dev stack's, whose cache the tests would empty.
 */
final readonly class ThrowawayRedis
{
    private const string IMAGE = 'valkey/valkey:8';

    public static function provide(): void
    {
        if ((string) getenv('REDIS_URL') !== '') {
            return;
        }
        $container = self::runDocker('run --detach --rm --publish 127.0.0.1::6379 ' . self::IMAGE);
        register_shutdown_function(static fn () => self::runDocker('stop --time 0 ' . $container));
        putenv('REDIS_URL=redis://' . self::runDocker('port ' . $container . ' 6379'));
        self::waitFor($container);
    }

    private static function waitFor(string $container): void
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            if (self::isAnswering($container)) {
                return;
            }
            usleep(100_000);
        }

        throw new \RuntimeException('Valkey did not answer within 5 s.');
    }

    private static function isAnswering(string $container): bool
    {
        exec('docker exec ' . $container . ' valkey-cli ping 2>&1', $output, $exitCode);

        return $exitCode === 0 && $output === ['PONG'];
    }

    private static function runDocker(string $command): string
    {
        exec('docker ' . $command, $output, $exitCode);
        if ($exitCode !== 0) {
            throw new \RuntimeException('Redis tests need Docker for a throwaway Valkey, or a REDIS_URL of your own.');
        }

        return $output[0] ?? '';
    }
}
