<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch\Support;

use App\Service\Outbound\Fetch\Support\FreshnessHeader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class FreshnessHeaderTest extends TestCase
{
    private const string NOW = 'Tue, 21 Jul 2026 12:00:00 GMT';
    private const string IN_AN_HOUR = 'Tue, 21 Jul 2026 13:00:00 GMT';
    private const string AN_HOUR_AGO = 'Tue, 21 Jul 2026 11:00:00 GMT';

    /** @param list<string> $headers */
    #[DataProvider('answers')]
    public function testAnAnswerNamesHowLongItStaysFresh(array $headers, int $seconds): void
    {
        $response = (new MockHttpClient(new MockResponse('', ['response_headers' => $headers])))
            ->request('GET', 'https://example.com/feed');

        self::assertSame(
            $seconds,
            FreshnessHeader::secondsFrom($response, new \DateTimeImmutable('2026-07-21 12:00:00 UTC')),
        );
    }

    /** @return iterable<string, array{list<string>, int}> */
    public static function answers(): iterable
    {
        $date = 'Date: ' . self::NOW;
        $inAnHour = 'Expires: ' . self::IN_AN_HOUR;

        yield 'nothing' => [[$date], 0];
        yield 'max-age among other directives' => [[$date, 'Cache-Control: public, max-age=900'], 900];
        yield 'a quoted max-age in another case' => [[$date, 'Cache-Control: Max-Age="900"'], 900];
        yield 'time already spent in a cache' => [[$date, 'Cache-Control: max-age=900', 'Age: 600'], 300];
        yield 'all of it spent in a cache' => [[$date, 'Cache-Control: max-age=900', 'Age: 1000'], 0];
        yield 'an unreadable age' => [[$date, 'Cache-Control: max-age=900', 'Age: old'], 900];
        yield 'a wait for shared caches only' => [[$date, 'Cache-Control: s-maxage=900'], 0];
        yield 'no-cache' => [[$date, 'Cache-Control: no-cache, max-age=900'], 0];
        yield 'no-store' => [[$date, 'Cache-Control: max-age=900, no-store'], 0];
        yield 'no-cache in a repeated header' => [
            [$date, 'Cache-Control: max-age=900', 'Cache-Control: no-cache'],
            0,
        ];
        yield 'max-age in a repeated header' => [[$date, 'Cache-Control: public', 'Cache-Control: max-age=900'], 900];
        yield 'max-age named twice, the first counts' => [[$date, 'Cache-Control: max-age=300, max-age=900'], 300];
        yield 'max-age wins over Expires' => [[$date, 'Cache-Control: max-age=0', $inAnHour], 0];
        yield 'Expires stands in for an unreadable max-age' => [
            [$date, 'Cache-Control: max-age=soon', $inAnHour],
            3600,
        ];
        yield 'Expires' => [[$date, $inAnHour], 3600];
        yield 'Expires with time spent in a cache' => [[$date, $inAnHour, 'Age: 600'], 3000];
        yield 'Expires counts from the Date of the answer' => [
            ['Date: ' . self::AN_HOUR_AGO, $inAnHour],
            7200,
        ];
        yield 'Expires without a Date' => [[$inAnHour], 3600];
        yield 'Expires: 0' => [[$date, 'Expires: 0'], 0];
        yield 'Expires: -1' => [[$date, 'Expires: -1'], 0];
        yield 'Expires in the past' => [[$date, 'Expires: ' . self::AN_HOUR_AGO], 0];
        yield 'more than an integer holds, left to the caller to cut' => [
            [$date, 'Cache-Control: max-age=99999999999999999999'],
            PHP_INT_MAX,
        ];
    }
}
