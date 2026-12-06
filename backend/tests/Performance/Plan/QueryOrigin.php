<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class QueryOrigin
{
    private const REPOSITORY_NAMESPACE = 'App\\Repository\\';
    private const APPLICATION_NAMESPACE = 'App\\';

    /** @param list<array{class?: string, function?: string}> $backtrace */
    public static function fromBacktrace(array $backtrace): string
    {
        foreach ([self::REPOSITORY_NAMESPACE, self::APPLICATION_NAMESPACE] as $namespace) {
            $origin = self::findFrame($backtrace, $namespace);
            if ($origin !== null) {
                return $origin;
            }
        }

        throw new \LogicException('No App\\ frame in the backtrace of a statement; cannot name its origin.');
    }

    /** @param list<array{class?: string, function?: string}> $backtrace */
    private static function findFrame(array $backtrace, string $namespace): ?string
    {
        foreach ($backtrace as $frame) {
            $class = $frame['class'] ?? '';
            $function = $frame['function'] ?? '';
            if ($function === '' || !str_starts_with($class, $namespace)) {
                continue;
            }

            return substr((string) strrchr('\\' . $class, '\\'), 1) . '::' . $function;
        }

        return null;
    }
}
