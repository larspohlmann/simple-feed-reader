<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Support;

use Symfony\Contracts\HttpClient\ResponseInterface;

/** How long an answer may be reused (RFC 9111), read as a private cache: `s-maxage` is not for us. */
final class FreshnessHeader
{
    /** 0 for an answer that names no freshness; $now stands in for a missing `Date`. */
    public static function secondsFrom(ResponseInterface $response, \DateTimeImmutable $now): int
    {
        $directives = self::parseDirectives($response);
        if (isset($directives['no-cache']) || isset($directives['no-store'])) {
            return 0;
        }

        $lifetime = HeaderTime::parseSeconds($directives['max-age'] ?? null)
            ?? self::secondsUntilExpiry($response, $now);
        $age = HeaderTime::parseSeconds(ResponseHeader::first($response, 'age')) ?? 0;

        return max(0, $lifetime - $age);
    }

    /** @return array<string, string> the first value of each directive, by its lower-case name */
    private static function parseDirectives(ResponseInterface $response): array
    {
        $directives = [];
        foreach (explode(',', implode(',', ResponseHeader::all($response, 'cache-control'))) as $directive) {
            [$name, $value] = [...explode('=', $directive, 2), ''];
            $directives += [strtolower(trim($name)) => trim($value, " \t\"")];
        }

        return $directives;
    }

    private static function secondsUntilExpiry(ResponseInterface $response, \DateTimeImmutable $now): int
    {
        $expiresAt = HeaderTime::parseDate(ResponseHeader::first($response, 'expires'));
        if (null === $expiresAt) {
            return 0;
        }
        $answeredAt = HeaderTime::parseDate(ResponseHeader::first($response, 'date')) ?? $now;

        return $expiresAt->getTimestamp() - $answeredAt->getTimestamp();
    }

    private function __construct()
    {
    }
}
