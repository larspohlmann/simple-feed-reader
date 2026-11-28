<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon\Support;

final class MastodonIds
{
    public static function atOrBefore(string $id, string $other): bool
    {
        return self::compare($id, $other) <= 0;
    }

    /** @param non-empty-list<string> $ids */
    public static function newest(array $ids): string
    {
        return array_reduce(
            $ids,
            static fn (string $newest, string $id): string => self::compare($id, $newest) > 0
                ? $id
                : $newest,
            $ids[0],
        );
    }

    /** Ids are digit strings that may outgrow an int: compare by length, then digit by digit. */
    public static function compare(string $id, string $other): int
    {
        return \strlen($id) <=> \strlen($other) ?: strcmp($id, $other);
    }

    private function __construct()
    {
    }
}
