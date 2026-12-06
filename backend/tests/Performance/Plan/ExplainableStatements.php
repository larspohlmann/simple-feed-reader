<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class ExplainableStatements
{
    private const array EXPLAINED = [
        '/^[\s(]*(?:SELECT|WITH|UPDATE|DELETE)\b/i',
        '/^\s*INSERT\b(?:(?!\bVALUES?\b).)*\bSELECT\b/is',
    ];
    private const array DROPPED = [
        '/^\s*"?(?:SAVEPOINT|RELEASE\s+SAVEPOINT|SET|START\s+TRANSACTION|BEGIN|COMMIT|ROLLBACK)\b/i',
        '/^\s*(?:INSERT|REPLACE)\b(?:(?!\bSELECT\b).)*\bVALUES?\b/is',
    ];

    /** @throws \LogicException on a kind of statement neither list names, so none slips past unexplained */
    public static function isExplained(string $sql): bool
    {
        if (self::matchesAny(self::EXPLAINED, $sql)) {
            return true;
        }
        if (self::matchesAny(self::DROPPED, $sql)) {
            return false;
        }

        throw new \LogicException('The perf harness neither explains nor drops this kind of statement: ' . $sql);
    }

    /** @param list<string> $patterns */
    private static function matchesAny(array $patterns, string $sql): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $sql) === 1) {
                return true;
            }
        }

        return false;
    }
}
