<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class StatementFingerprint
{
    private const NOT_AN_ALIAS = [
        'WHERE', 'INNER', 'LEFT', 'RIGHT', 'CROSS', 'OUTER', 'NATURAL', 'JOIN', 'STRAIGHT_JOIN', 'ON', 'USING',
        'SET', 'IGNORE', 'FORCE', 'USE', 'GROUP', 'ORDER', 'HAVING', 'LIMIT', 'UNION', 'FOR', 'LOCK', 'PARTITION',
        'SELECT', 'VALUES',
    ];

    public static function fromSql(string $sql): string
    {
        $statement = trim((string) preg_replace('/\s+/', ' ', $sql));
        $statement = (string) preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/", '?', $statement);
        $statement = (string) preg_replace('/(?<![\w`.])\d+(?:\.\d+)?(?![\w`])/', '?', $statement);
        $statement = (string) preg_replace('/\bIN \(\s*\?(?:\s*,\s*\?)*\s*\)/i', 'IN (?+)', $statement);

        return (string) preg_replace('/\bVALUES (\([^()]*\))(?:, ?\([^()]*\))+/i', 'VALUES $1+', $statement);
    }

    public static function key(string $origin, string $fingerprint): string
    {
        return $origin . ' ' . substr(sha1($fingerprint), 0, 10);
    }

    /** @return array<string, string> alias => table name */
    public static function tableAliases(string $sql): array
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
