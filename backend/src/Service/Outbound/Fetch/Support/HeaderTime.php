<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Support;

/** The two forms in which a header states a time (RFC 9110): a number of seconds, or an HTTP date. */
final class HeaderTime
{
    private const string SECONDS = '/^\d+$/D';
    private const string HTTP_DATE = 'D, d M Y H:i:s \G\M\T';

    public static function parseSeconds(?string $header): ?int
    {
        $value = trim($header ?? '');

        return 1 === preg_match(self::SECONDS, $value) ? (int) $value : null;
    }

    public static function parseDate(?string $header): ?\DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat(self::HTTP_DATE, trim($header ?? '')) ?: null;
    }

    private function __construct()
    {
    }
}
