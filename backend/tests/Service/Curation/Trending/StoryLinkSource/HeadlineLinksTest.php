<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\StoryLinkSource;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\HeadlineOverlapModel;
use App\Service\Curation\Trending\Model\NearMissModel;
use App\Service\Curation\Trending\Model\StoryLinkModel;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Service\Curation\Trending\StoryLinkSource\HeadlineLinks;
use App\Tests\Support\TrendingRuns;
use PHPUnit\Framework\TestCase;

final class HeadlineLinksTest extends TestCase
{
    public function testAShareOfExactlyThirtyPercentLinks(): void
    {
        self::assertTrue((new HeadlineLinks())->admits(new HeadlineOverlapModel(1, 2, 15.0, 50.0)));
    }

    public function testAShareBetweenThirtyAndFortyPercentLinks(): void
    {
        self::assertTrue((new HeadlineLinks())->admits(new HeadlineOverlapModel(1, 2, 14.0, 40.0)));
    }

    public function testAWeightJustUnderFourteenDoesNotLink(): void
    {
        self::assertFalse((new HeadlineLinks())->admits(new HeadlineOverlapModel(1, 2, 13.99, 20.0)));
    }

    public function testAShareJustUnderThirtyPercentDoesNotLink(): void
    {
        self::assertFalse((new HeadlineLinks())->admits(new HeadlineOverlapModel(1, 2, 15.0, 50.01)));
    }

    public function testThreeSharedRareHeadlineStemsLinkTwoFeeds(): void
    {
        $run = self::dayPair(10, 20, '2031-05-14 09:00:00');

        $links = (new HeadlineLinks())->links($run);

        self::assertCount(1, $links);
        self::assertSame('1:2', $links[0]->pairKey());
        self::assertEqualsWithDelta(3 * log(1502 / 3), $links[0]->strength, 0.0001);
    }

    public function testLinksTouchingAnEntryAreItsLinksToEarlierEntries(): void
    {
        $run = TrendingRuns::buildHeadlineRun(
            TrendingWindow::Day,
            [
                TrendingRuns::VOLCANO_HEADLINE,
                TrendingRuns::VOLCANO_REPLY_HEADLINE,
                'Vulkan Ausbruch Island live',
                'Island Vulkan Ausbruch: Flughafen zu',
            ],
            '2031-05-14 09:00:00',
        );
        $links = new HeadlineLinks();
        $toFour = array_values(array_filter(
            $links->links($run),
            static fn (StoryLinkModel $link): bool => $link->secondEntryId === 4,
        ));

        self::assertNotSame([], $toFour);
        self::assertEquals($toFour, $links->linksTouching($run, [4]));
    }

    public function testTwoSharedStemsWeighTooLittle(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $entry = TrendingRuns::entry(1, 10, 'Vulkan Island', '2031-05-14 08:00:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(2, 20, 'Island Vulkan', '2031-05-14 09:00:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));

        self::assertSame([], (new HeadlineLinks())->links($run));
    }

    public function testAHeavyLighterEntryFailsTheShareRule(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $entry = TrendingRuns::entry(
            1,
            10,
            'Vulkan Ausbruch Island Reykjavik Flughafen Asche Lava Notstand Evakuierung Flugverbot',
            '2031-05-14 08:00:00',
        );
        $run->add($entry, [], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(
            2,
            20,
            'Vulkan Ausbruch Island Reise Hotel Strand Sonne Meer Urlaub Wetter Wandern',
            '2031-05-14 09:00:00',
        );
        $run->add($entry, [], TrendingRuns::analyse($entry));

        self::assertSame([], (new HeadlineLinks())->links($run));
    }

    public function testACompoundLinksItsSplitSpelling(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $entry = TrendingRuns::germanEntry(1, 10, 'Huang: Spionageverdacht im Senat', '2031-05-14 08:00:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::germanEntry(2, 20, 'Huang: Spionage-Verdacht', '2031-05-14 09:00:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));

        self::assertSame(['1:2'], array_map(
            static fn (StoryLinkModel $link): string => $link->pairKey(),
            (new HeadlineLinks())->links($run),
        ));
    }

    public function testOneFeedNeverLinksToItself(): void
    {
        self::assertSame([], (new HeadlineLinks())->links(self::dayPair(10, 10, '2031-05-14 09:00:00')));
    }

    public function testTheDayWindowLinksAcrossThirtySixHoursAndNoFurther(): void
    {
        $links = new HeadlineLinks();

        self::assertCount(1, $links->links(self::dayPair(10, 20, '2031-05-14 12:00:00')));
        self::assertSame([], $links->links(self::dayPair(10, 20, '2031-05-14 12:00:01')));
    }

    public function testTheWeekWindowLinksAcrossFortyEightHoursAndNoFurther(): void
    {
        $links = new HeadlineLinks();

        self::assertCount(1, $links->links(self::weekPair('2031-05-14 00:00:00')));
        self::assertSame([], $links->links(self::weekPair('2031-05-14 00:00:01')));
    }

    public function testAPairFailingOnlyTheWeightIsANearMissWithItsNumbers(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $entry = TrendingRuns::entry(1, 10, 'Vulkan Island', '2031-05-14 08:00:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(2, 20, 'Island Vulkan', '2031-05-14 09:00:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));

        self::assertSame(['shared weight 12.4 < 14'], self::rulesOf((new HeadlineLinks())->nearMisses($run)));
    }

    public function testAPairFailingOnlyTheGapIsANearMiss(): void
    {
        $run = self::weekPair('2031-05-14 04:00:00');

        self::assertSame(['gap 52.0 h > 48 h'], self::rulesOf((new HeadlineLinks())->nearMisses($run)));
    }

    public function testAPairFailingOnlyTheShareIsANearMiss(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $entry = TrendingRuns::entry(
            1,
            10,
            'Vulkan Ausbruch Island Reykjavik Flughafen Asche Lava Notstand Evakuierung Flugverbot',
            '2031-05-14 08:00:00',
        );
        $run->add($entry, [], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(
            2,
            20,
            'Vulkan Ausbruch Island Reise Hotel Strand Sonne Meer Urlaub Wetter Wandern',
            '2031-05-14 09:00:00',
        );
        $run->add($entry, [], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(
            3,
            10,
            'Reykjavik Flughafen Asche Lava Notstand Evakuierung',
            '2031-05-14 09:30:00',
        );
        $run->add($entry, [], TrendingRuns::analyse($entry));

        self::assertSame(
            ['share of the lighter entry 0.298 < 0.3'],
            self::rulesOf((new HeadlineLinks())->nearMisses($run)),
        );
    }

    public function testAPairFailingTwoRulesOrNoneIsNoNearMiss(): void
    {
        $links = new HeadlineLinks();
        $twoRules = TrendingRuns::of(TrendingWindow::Day);
        $entry = TrendingRuns::entry(1, 10, 'Vulkan Island', '2031-05-12 00:00:00');
        $twoRules->add($entry, [], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(2, 20, 'Island Vulkan', '2031-05-14 00:00:00');
        $twoRules->add($entry, [], TrendingRuns::analyse($entry));

        self::assertSame([], $links->nearMisses($twoRules));
        self::assertSame([], $links->nearMisses(self::dayPair(10, 20, '2031-05-14 08:00:00')));
    }

    public function testAPairOfOneFeedFailingOnlyTheWeightIsNoNearMiss(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $entry = TrendingRuns::entry(1, 10, 'Vulkan Island', '2031-05-14 08:00:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(2, 10, 'Island Vulkan', '2031-05-14 09:00:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));

        self::assertSame([], (new HeadlineLinks())->nearMisses($run));
    }

    /**
     * @param list<NearMissModel> $nearMisses
     *
     * @return list<string>
     */
    private static function rulesOf(array $nearMisses): array
    {
        return array_map(static fn (NearMissModel $nearMiss): string => $nearMiss->failedRule, $nearMisses);
    }

    private static function dayPair(int $firstFeedId, int $secondFeedId, string $secondDate): TrendingRun
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        $entry = TrendingRuns::entry(1, $firstFeedId, TrendingRuns::VOLCANO_HEADLINE, '2031-05-13 00:00:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(2, $secondFeedId, TrendingRuns::VOLCANO_REPLY_HEADLINE, $secondDate);
        $run->add($entry, [], TrendingRuns::analyse($entry));

        return $run;
    }

    private static function weekPair(string $secondDate): TrendingRun
    {
        $run = TrendingRuns::of(TrendingWindow::Week);
        $entry = TrendingRuns::entry(1, 10, TrendingRuns::VOLCANO_HEADLINE, '2031-05-12 00:00:00');
        $run->add($entry, [], TrendingRuns::analyse($entry));
        $entry = TrendingRuns::entry(2, 20, TrendingRuns::VOLCANO_REPLY_HEADLINE, $secondDate);
        $run->add($entry, [], TrendingRuns::analyse($entry));

        return $run;
    }
}
