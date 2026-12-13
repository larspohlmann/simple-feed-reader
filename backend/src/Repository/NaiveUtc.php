<?php

declare(strict_types=1);

namespace App\Repository;

/** Reads and writes a datetime a native query handles: Doctrine stores wall-clock UTC without an offset. */
final class NaiveUtc
{
    public static function parse(string $stored): \DateTimeImmutable
    {
        return new \DateTimeImmutable($stored, new \DateTimeZone('UTC'));
    }

    public static function format(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
