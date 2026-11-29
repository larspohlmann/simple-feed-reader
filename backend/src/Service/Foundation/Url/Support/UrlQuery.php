<?php

declare(strict_types=1);

namespace App\Service\Foundation\Url\Support;

final class UrlQuery
{
    /** @return array<array-key, mixed> the decoded query parameters; empty when the URL has none */
    public static function parseParameters(string $url): array
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $parameters);

        return $parameters;
    }

    private function __construct()
    {
    }
}
