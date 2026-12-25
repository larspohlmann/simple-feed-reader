<?php

/** Runs a command with a throwaway Valkey behind REDIS_URL: without one the Redis tests skip and kill no mutant. */

declare(strict_types=1);

use App\Tests\CoverageMap\ThrowawayRedis;

require dirname(__DIR__) . '/vendor/autoload.php';

ThrowawayRedis::provide();
passthru(implode(' ', array_map(escapeshellarg(...), array_slice($argv, 1))), $exitCode);
exit($exitCode);
