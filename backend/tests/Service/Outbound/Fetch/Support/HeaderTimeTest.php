<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch\Support;

use App\Service\Outbound\Fetch\Support\HeaderTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HeaderTimeTest extends TestCase
{
    #[DataProvider('seconds')]
    public function testReadsANumberOfSeconds(?string $header, ?int $seconds): void
    {
        self::assertSame($seconds, HeaderTime::parseSeconds($header));
    }

    /** @return iterable<string, array{?string, ?int}> */
    public static function seconds(): iterable
    {
        yield 'seconds' => ['120', 120];
        yield 'padded' => [' 30 ', 30];
        yield 'more than an integer holds' => ['99999999999999999999', PHP_INT_MAX];
        yield 'negative' => ['-5', null];
        yield 'a date' => ['Wed, 21 Oct 2026 07:28:00 GMT', null];
        yield 'absent' => [null, null];
    }

    #[DataProvider('dates')]
    public function testReadsAnHttpDate(?string $header, ?string $instant): void
    {
        self::assertSame($instant, HeaderTime::parseDate($header)?->format('Y-m-d H:i:s'));
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function dates(): iterable
    {
        yield 'a date' => ['Wed, 21 Oct 2026 07:28:00 GMT', '2026-10-21 07:28:00'];
        yield 'padded' => [' Wed, 21 Oct 2026 07:28:00 GMT ', '2026-10-21 07:28:00'];
        yield 'seconds' => ['120', null];
        yield 'nonsense' => ['soon', null];
        yield 'absent' => [null, null];
    }
}
