<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class TableAliases
{
    private const NOT_AN_ALIAS = [
        'WHERE', 'INNER', 'LEFT', 'RIGHT', 'CROSS', 'OUTER', 'NATURAL', 'JOIN', 'STRAIGHT_JOIN', 'ON', 'USING',
        'SET', 'IGNORE', 'FORCE', 'USE', 'GROUP', 'ORDER', 'HAVING', 'LIMIT', 'UNION', 'FOR', 'LOCK', 'PARTITION',
        'SELECT', 'VALUES',
    ];

    /** @return array<string, string> alias => table name */
    public static function parseAliases(string $sql): array
    {
        $pattern = '/\b(?:FROM|JOIN|UPDATE)\s+`?(\w+)`?(?:\s+(?:AS\s+)?`?(\w+)`?)?/i';
        preg_match_all($pattern, $sql, $matches, PREG_SET_ORDER);

        $aliases = [];
        foreach ($matches as $match) {
            $alias = $match[2] ?? '';
            if ($alias === '' || in_array(strtoupper($alias), self::NOT_AN_ALIAS, true)) {
                continue;
            }
            $aliases[$alias] = $match[1];
        }

        return $aliases;
    }
}
