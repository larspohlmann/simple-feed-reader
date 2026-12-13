<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Pass;

use App\Service\Curation\Trending\Pass\EntryTimeline;
use PHPUnit\Framework\TestCase;

final class EntryTimelineTest extends TestCase
{
    private const int MAX_GAP_SECONDS = 3600;

    public function testTheNewestComeFirstAndTiesGoToTheHigherId(): void
    {
        $timeline = new EntryTimeline(self::MAX_GAP_SECONDS);
        foreach ([1 => '09:00', 2 => '09:00', 3 => '09:00', 4 => '10:00', 5 => '08:00'] as $entryId => $time) {
            $timeline->add($entryId, self::at($time), self::at('12:00'));
        }

        self::assertSame([4, 3, 2], $timeline->pickNewest([5, 1, 2, 3, 4], 3));
    }

    public function testOnlyEntriesArrivedStrictlyAfterTheMomentArriveInAscendingIds(): void
    {
        $timeline = new EntryTimeline(self::MAX_GAP_SECONDS);
        $timeline->add(3, self::at('09:00'), self::at('12:01'));
        $timeline->add(1, self::at('09:00'), self::at('12:02'));
        $timeline->add(2, self::at('09:00'), self::at('12:00'));

        self::assertSame([1, 3], $timeline->collectArrivedAfter(self::at('12:00')));
    }

    public function testEntriesAsFarApartAsTheMaximumGapAreWithinIt(): void
    {
        $timeline = new EntryTimeline(self::MAX_GAP_SECONDS);
        $timeline->add(1, self::at('09:00'), self::at('12:00'));
        $timeline->add(2, self::at('10:00'), self::at('12:00'));
        $timeline->add(3, self::at('10:00:01'), self::at('12:00'));

        self::assertSame(3600, $timeline->gapSeconds(2, 1));
        self::assertTrue($timeline->withinGap(1, 2));
        self::assertFalse($timeline->withinGap(1, 3));
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2031-05-14 ' . $time, new \DateTimeZone('UTC'));
    }
}
