<?php

declare(strict_types=1);

namespace App\Doctrine\ContentWrite;

final readonly class WrittenTables
{
    private const array WRITE_KEYWORDS = ['INSERT', 'UPDATE', 'DELETE', 'REPLACE'];

    private const string WRITTEN_TABLE = '/^(?:INSERT\s+(?:OR\s+\w+\s+|IGNORE\s+)?INTO|REPLACE\s+INTO'
        . '|UPDATE(?:\s+OR\s+\w+|\s+IGNORE)?|DELETE\s+FROM)\s+[`"]?(\w+)/i';

    /** Runs on every statement, so a read costs a prefix check and never a regex. */
    public static function parseTable(string $sql): ?string
    {
        $statement = self::skipLeadingComments($sql);
        if (!self::startsWithWriteKeyword($statement)) {
            return null;
        }

        return preg_match(self::WRITTEN_TABLE, $statement, $match) === 1 ? strtolower($match[1]) : null;
    }

    private static function startsWithWriteKeyword(string $statement): bool
    {
        $head = strtoupper(substr($statement, 0, 7));
        foreach (self::WRITE_KEYWORDS as $keyword) {
            if (str_starts_with($head, $keyword)) {
                return true;
            }
        }

        return false;
    }

    private static function skipLeadingComments(string $sql): string
    {
        $statement = ltrim($sql);
        while (str_starts_with($statement, '--') || str_starts_with($statement, '/*')) {
            $terminator = str_starts_with($statement, '--') ? "\n" : '*/';
            $end = strpos($statement, $terminator);
            if ($end === false) {
                return '';
            }
            $statement = ltrim(substr($statement, $end + \strlen($terminator)));
        }

        return $statement;
    }
}
