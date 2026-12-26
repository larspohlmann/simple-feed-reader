<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest\Pass;

use App\Service\Outbound\Mail\Digest\Model\DealtSectionModel;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;
use App\Service\Outbound\Mail\Digest\Pass\DigestDealing;
use PHPUnit\Framework\TestCase;

final class DigestDealingTest extends TestCase
{
    public function testASectionShowsAtMostTwentyAndCountsAll(): void
    {
        self::assertSame(['A' => [range(1, 20), 25]], self::deal(['A' => range(1, 25)]));
    }

    public function testTheMailShowsAtMostSixtyDealtInTurn(): void
    {
        $dealt = self::deal(['A' => range(1, 20), 'B' => range(21, 40), 'C' => range(41, 60), 'D' => range(61, 80)]);

        self::assertSame(['A' => 15, 'B' => 15, 'C' => 15, 'D' => 15], self::countShown($dealt));
        self::assertSame(['A' => 20, 'B' => 20, 'C' => 20, 'D' => 20], self::countTotals($dealt));
    }

    public function testAShortSectionLeavesItsPlacesToTheOthers(): void
    {
        $dealt = self::deal(['A' => range(1, 20), 'B' => range(21, 40), 'C' => range(41, 45), 'D' => range(46, 65)]);

        self::assertSame(['A' => 19, 'B' => 18, 'C' => 5, 'D' => 18], self::countShown($dealt));
    }

    public function testASectionBeyondTheLastPlaceKeepsItsCount(): void
    {
        $entryIdsByTitle = [];
        foreach (range(1, 61) as $entryId) {
            $entryIdsByTitle['Section ' . $entryId] = [$entryId];
        }

        $dealt = self::deal($entryIdsByTitle);

        self::assertCount(61, $dealt);
        self::assertSame([[60], 1], $dealt['Section 60']);
        self::assertSame([[], 1], $dealt['Section 61']);
    }

    public function testAnArticleOfTwoSectionsGoesToTheOneWhoseTurnReachesItFirst(): void
    {
        self::assertSame(
            ['A' => [range(1, 8), 8], 'B' => [[9], 1]],
            self::deal(['A' => range(1, 9), 'B' => [9]]),
        );
    }

    public function testTheOtherSectionMovesUpItsNextArticle(): void
    {
        self::assertSame(['A' => [[1, 2], 2], 'B' => [[3], 1]], self::deal(['A' => [1, 2], 'B' => [1, 3]]));
    }

    public function testASectionWhoseArticlesStandElsewhereIsLeftOut(): void
    {
        self::assertSame(['A' => [[1], 1]], self::deal(['A' => [1], 'B' => [1]]));
    }

    public function testACopyCountsAsTheSameArticle(): void
    {
        self::assertSame(
            ['A' => [[10], 1], 'B' => [[30], 1]],
            self::deal(['A' => [10], 'B' => [20, 30]], [10 => 10, 20 => 10, 30 => 30]),
        );
    }

    public function testTwoCopiesInOneSectionShowAndCountOnce(): void
    {
        self::assertSame(['A' => [[10], 1]], self::deal(['A' => [10, 20]], [10 => 10, 20 => 10]));
    }

    public function testASharedArticleThatIsNotShownCountsInBothSections(): void
    {
        $dealt = self::deal(['A' => range(1, 25), 'B' => [...range(101, 120), 25]]);

        self::assertSame(['A' => 25, 'B' => 21], self::countTotals($dealt));
    }

    public function testAnEntryThatIsGoneTakesNoPlace(): void
    {
        self::assertSame(['A' => [[2], 1]], self::deal(['A' => [1, 2]], [2 => 2]));
    }

    /**
     * @param array<string, non-empty-list<int>> $entryIdsByTitle
     * @param ?array<int, int>                   $articleByEntry  null numbers each entry as its own article
     *
     * @return array<string, array{list<int>, int}> by title, the shown ids and the total
     */
    private static function deal(array $entryIdsByTitle, ?array $articleByEntry = null): array
    {
        $sections = [];
        foreach ($entryIdsByTitle as $title => $entryIds) {
            $sections[] = new DigestSectionModel('digest.part_rules', $title, 'more', $entryIds);
        }
        $entryIds = array_merge(...array_values($entryIdsByTitle));
        $dealing = new DigestDealing($sections, $articleByEntry ?? array_combine($entryIds, $entryIds));

        $dealt = [];
        foreach ($dealing->deal() as $section) {
            $dealt[$section->section->title] = [$section->shownIds, $section->totalCount];
        }

        return $dealt;
    }

    /**
     * @param array<string, array{list<int>, int}> $dealt
     *
     * @return array<string, int>
     */
    private static function countShown(array $dealt): array
    {
        return array_map(static fn (array $section): int => \count($section[0]), $dealt);
    }

    /**
     * @param array<string, array{list<int>, int}> $dealt
     *
     * @return array<string, int>
     */
    private static function countTotals(array $dealt): array
    {
        return array_map(static fn (array $section): int => $section[1], $dealt);
    }
}
