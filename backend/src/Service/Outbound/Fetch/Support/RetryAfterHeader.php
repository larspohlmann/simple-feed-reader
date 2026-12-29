<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Support;

final class RetryAfterHeader
{
    /** Only the delay form; a value we cannot read, a date included, names no wait. */
    public static function seconds(?string $header): ?int
    {
        return HeaderTime::parseSeconds($header);
    }

    /** The delay form, or an HTTP date (RFC 9110) counted from $now; a date already past names no wait. */
    public static function secondsFrom(?string $header, \DateTimeImmutable $now): ?int
    {
        $delay = self::seconds($header);
        if (null !== $delay) {
            return $delay;
        }

        $reopensAt = HeaderTime::parseDate($header);
        if (null === $reopensAt) {
            return null;
        }
        $seconds = $reopensAt->getTimestamp() - $now->getTimestamp();

        return $seconds > 0 ? $seconds : null;
    }

    private function __construct()
    {
    }
}
