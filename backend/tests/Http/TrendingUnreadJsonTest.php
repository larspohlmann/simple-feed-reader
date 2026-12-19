<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\TrendingUnreadJson;
use PHPUnit\Framework\TestCase;

final class TrendingUnreadJsonTest extends TestCase
{
    public function testNamesEachStorysUnreadEntryIds(): void
    {
        self::assertSame(
            ['stories' => [['id' => 12, 'unreadEntryIds' => [501, 603]], ['id' => 14, 'unreadEntryIds' => []]]],
            TrendingUnreadJson::from([12 => [501, 603], 14 => []]),
        );
    }

    public function testNamesNoStoryWhenTheWindowShowsNone(): void
    {
        self::assertSame(['stories' => []], TrendingUnreadJson::from([]));
    }
}
