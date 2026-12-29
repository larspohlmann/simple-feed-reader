<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Feed\Model;

use App\Service\Ingestion\Feed\Model\PublisherWaitModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublisherWaitModelTest extends TestCase
{
    #[DataProvider('waits')]
    public function testNeitherWaitIsLongerThanADay(
        int $freshForSeconds,
        int $ttlMinutes,
        int $expectedSeconds,
        int $expectedMinutes,
    ): void {
        $wait = new PublisherWaitModel($freshForSeconds, $ttlMinutes);

        self::assertSame($expectedSeconds, $wait->freshForSeconds);
        self::assertSame($expectedMinutes, $wait->ttlMinutes);
    }

    /** @return iterable<string, array{int, int, int, int}> */
    public static function waits(): iterable
    {
        yield 'short waits' => [900, 60, 900, 60];
        yield 'exactly a day' => [86400, 1440, 86400, 1440];
        yield 'just over a day' => [86401, 1441, 86400, 1440];
        yield 'the largest integer' => [PHP_INT_MAX, PHP_INT_MAX, 86400, 1440];
    }

    public function testNoneAsksForNoWait(): void
    {
        self::assertSame(0, PublisherWaitModel::none()->freshForSeconds);
        self::assertSame(0, PublisherWaitModel::none()->ttlMinutes);
    }
}
