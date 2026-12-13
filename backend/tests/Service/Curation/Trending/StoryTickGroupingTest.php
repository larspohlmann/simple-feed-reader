<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\StoredStoryModel;
use App\Service\Curation\Trending\Model\StoryAssignmentModel;
use App\Service\Curation\Trending\Model\StoryLinkModel;
use App\Service\Curation\Trending\Model\StoryMatchModel;
use App\Service\Curation\Trending\Model\StoryMemberModel;
use App\Service\Curation\Trending\Model\StoryMergeModel;
use App\Service\Curation\Trending\StoryLinks;
use App\Service\Curation\Trending\StoryLinkSource\StoryLinkSourceInterface;
use App\Service\Curation\Trending\StoryTickGrouping;
use App\Tests\Support\TrendingRuns;
use App\Tests\Support\TrendingWiring;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class StoryTickGroupingTest extends TestCase
{
    private const string VOLCANO = TrendingRuns::VOLCANO_HEADLINE;
    private const string VOLCANO_TODAY = TrendingRuns::VOLCANO_REPLY_HEADLINE;
    private const string VOLCANO_LIVE = 'Island Vulkan Ausbruch live';
    private const string VOLCANO_AIRPORT = 'Vulkan Ausbruch Island: Flughafen zu';
    private const string VOLCANO_STILL_TODAY = 'Island Vulkan Ausbruch heute';
    private const string ELECTION = 'Wahl in Berlin';
    private const string RAIL_STRIKE = 'Streik bei der Bahn';
    private const string FOOTBALL = 'Fussball Bundesliga Tabelle';
    private const string AIRPORT_STRIKE = 'Flughafen Keflavik gesperrt Streik';
    private const string AIRPORT_STRIKE_TODAY = 'Streik Flughafen Keflavik gesperrt heute';
    private const string AIRPORT_STRIKE_LIVE = 'Streik Flughafen Keflavik gesperrt live';
    private const string VOLCANO_AND_AIRPORT = 'Vulkan Ausbruch Island Flughafen Keflavik gesperrt Streik';

    public function testAnArrivedEntryJoinsTheStoredStoryItLinksToHalfOf(): void
    {
        $match = self::group(
            [self::VOLCANO, self::VOLCANO_TODAY, self::ELECTION, self::VOLCANO_LIVE],
            [4],
            [1 => 7, 2 => 7, 3 => 7],
        );

        self::assertSame([], $match->merges);
        self::assertCount(1, $match->assignments);
        self::assertSame(7, $match->assignments[0]->storyId);
        self::assertSame([1, 2, 3], $match->assignments[0]->storedEntryIds);
        self::assertSame([4], self::readJoining($match->assignments[0]));
    }

    public function testAnArrivedEntryTheStoryAlreadyHoldsUnplacedIsStoredNotJoining(): void
    {
        $match = self::group(
            [self::VOLCANO, self::VOLCANO_TODAY, self::ELECTION, self::VOLCANO_LIVE],
            [4],
            [1 => 7, 2 => 7, 3 => 7],
            [7 => [4]],
        );

        self::assertSame([1, 2, 3, 4], $match->assignments[0]->storedEntryIds);
        self::assertSame([], self::readJoining($match->assignments[0]));
    }

    public function testAnArrivedEntryTheMergedStoryHoldsUnplacedIsStoredNotJoining(): void
    {
        $match = self::group(
            [self::VOLCANO, self::VOLCANO_TODAY, self::VOLCANO_LIVE, self::VOLCANO_AIRPORT, self::VOLCANO_STILL_TODAY],
            [5],
            [1 => 7, 2 => 7, 3 => 9, 4 => 9],
            [9 => [5]],
        );

        self::assertEquals([new StoryMergeModel(7, 9)], $match->merges);
        self::assertSame([1, 2, 3, 4, 5], $match->assignments[0]->storedEntryIds);
        self::assertSame([], self::readJoining($match->assignments[0]));
    }

    public function testAnArrivedMemberLinkingToAnotherStoryTooNarrowlyToBridgeStaysInItsOwn(): void
    {
        $match = self::group(
            [
                self::VOLCANO,
                self::VOLCANO_TODAY,
                self::AIRPORT_STRIKE,
                self::AIRPORT_STRIKE_TODAY,
                self::AIRPORT_STRIKE_LIVE,
            ],
            [5],
            [1 => 7, 2 => 7, 3 => 9, 4 => 9],
            [7 => [5]],
        );

        self::assertSame([], $match->merges);
        self::assertCount(1, $match->assignments);
        self::assertSame(7, $match->assignments[0]->storyId);
        self::assertSame([1, 2, 5], $match->assignments[0]->storedEntryIds);
        self::assertSame([], self::readJoining($match->assignments[0]));
    }

    public function testAnArrivedMemberBridgingItsStoryToAnOlderOneMergesThemIntoTheOlder(): void
    {
        $match = self::group(
            [self::VOLCANO, self::VOLCANO_TODAY, self::VOLCANO_LIVE, self::VOLCANO_AIRPORT, self::VOLCANO_STILL_TODAY],
            [5],
            [1 => 7, 2 => 7, 3 => 9, 4 => 9],
            [9 => [5]],
        );

        self::assertEquals([new StoryMergeModel(7, 9)], $match->merges);
        self::assertCount(1, $match->assignments);
        self::assertSame(7, $match->assignments[0]->storyId);
        self::assertSame([], self::readJoining($match->assignments[0]));
    }

    public function testAnOlderUnplacedMemberAnArrivalLinksToStaysInItsStoryInsteadOfPairingWithIt(): void
    {
        $match = self::group(
            [self::ELECTION, self::VOLCANO, self::RAIL_STRIKE, self::VOLCANO_TODAY],
            [4],
            [1 => 7, 3 => 7],
            [7 => [2]],
        );

        self::assertEquals(new StoryMatchModel([], [], 0), $match);
    }

    public function testAnArrivedEntryLinkingToTooFewOfAStoryStartsNothingWithIt(): void
    {
        $match = self::group(
            [self::VOLCANO, self::ELECTION, self::RAIL_STRIKE, self::FOOTBALL, self::VOLCANO_TODAY],
            [5],
            [1 => 7, 2 => 7, 3 => 7, 4 => 7],
        );

        self::assertEquals(new StoryMatchModel([], [], 0), $match);
    }

    public function testTwoArrivedEntriesFromTwoFeedsStartAStory(): void
    {
        $match = self::group(
            [self::ELECTION, self::RAIL_STRIKE, self::FOOTBALL, self::VOLCANO, self::VOLCANO_TODAY],
            [4, 5],
            [1 => 7, 2 => 7, 3 => 7],
        );

        self::assertSame([], $match->merges);
        self::assertCount(1, $match->assignments);
        self::assertNull($match->assignments[0]->storyId);
        self::assertSame([], $match->assignments[0]->storedEntryIds);
        self::assertSame([4, 5], $match->assignments[0]->group->entryIds());
    }

    public function testAnArrivedEntryLinkedToAnUnplacedEntryOfAnotherFeedStartsAStoryWithIt(): void
    {
        $match = self::group(
            [self::ELECTION, self::VOLCANO, self::RAIL_STRIKE, self::VOLCANO_TODAY],
            [4],
            [1 => 7, 3 => 7],
        );

        self::assertCount(1, $match->assignments);
        self::assertNull($match->assignments[0]->storyId);
        self::assertSame([2, 4], $match->assignments[0]->group->entryIds());
    }

    public function testAnArrivedEntryBridgingTwoStoriesWhoseSamplesLinkMergesThemIntoTheOlder(): void
    {
        $match = self::group(
            [self::VOLCANO, self::VOLCANO_TODAY, self::VOLCANO_LIVE, self::VOLCANO_AIRPORT, self::VOLCANO_STILL_TODAY],
            [5],
            [1 => 7, 2 => 7, 3 => 9, 4 => 9],
        );

        self::assertEquals([new StoryMergeModel(7, 9)], $match->merges);
        self::assertCount(1, $match->assignments);
        self::assertSame(7, $match->assignments[0]->storyId);
        self::assertSame([1, 2, 3, 4], $match->assignments[0]->storedEntryIds);
        self::assertSame([5], self::readJoining($match->assignments[0]));
    }

    public function testANearBridgeWhoseSamplesDoNotLinkJoinsOneStoryAndMergesNothing(): void
    {
        $match = self::group(
            [
                self::VOLCANO,
                self::VOLCANO_TODAY,
                self::AIRPORT_STRIKE,
                self::AIRPORT_STRIKE_TODAY,
                self::VOLCANO_AND_AIRPORT,
            ],
            [5],
            [1 => 7, 2 => 7, 3 => 9, 4 => 9],
        );

        self::assertSame([], $match->merges);
        self::assertCount(1, $match->assignments);
        self::assertSame(9, $match->assignments[0]->storyId);
        self::assertSame([3, 4], $match->assignments[0]->storedEntryIds);
        self::assertSame([5], self::readJoining($match->assignments[0]));
    }

    public function testAReanalysedEntryAlreadyPlacedStaysWhereItIs(): void
    {
        $match = self::group(
            [self::VOLCANO, self::VOLCANO_TODAY, self::VOLCANO_LIVE, self::ELECTION],
            [3],
            [1 => 9, 2 => 9, 3 => 7, 4 => 7],
        );

        self::assertEquals(new StoryMatchModel([], [], 0), $match);
    }

    public function testAPlacementOutsideTheRunIsIgnored(): void
    {
        $match = self::group(
            [self::VOLCANO, self::VOLCANO_TODAY, self::ELECTION, self::VOLCANO_LIVE],
            [4],
            [1 => 7, 2 => 7, 3 => 7, 99 => 7],
        );

        self::assertCount(1, $match->assignments);
        self::assertSame([1, 2, 3], $match->assignments[0]->storedEntryIds);
        self::assertSame([1, 2, 3, 4], $match->assignments[0]->group->entryIds());
    }

    public function testALinkBetweenTwoArrivedEntriesOfOneFeedStartsNoStory(): void
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        foreach ([1 => self::VOLCANO, 2 => self::VOLCANO_TODAY] as $entryId => $headline) {
            $entry = TrendingRuns::entry($entryId, 1, $headline, '2031-05-07 08:00:00');
            $run->add($entry, [], TrendingRuns::analyse($entry));
        }
        $sameFeedLinks = self::createStub(StoryLinkSourceInterface::class);
        $sameFeedLinks->method('linksTouching')->willReturn([new StoryLinkModel(1, 2, 1.0)]);
        $storyLinks = new StoryLinks(new ServiceLocator([
            'same_feed' => static fn (): StoryLinkSourceInterface => $sameFeedLinks,
        ]));

        self::assertEquals(
            new StoryMatchModel([], [], 0),
            new StoryTickGrouping($storyLinks)->group($run, [1, 2], [], []),
        );
    }

    public function testNothingArrivedChangesNothing(): void
    {
        $match = self::group([self::VOLCANO, self::VOLCANO_TODAY], [], [1 => 7]);

        self::assertEquals(new StoryMatchModel([], [], 0), $match);
    }

    /**
     * @param list<string>          $headlines          one entry per headline, ids from 1, each in its own feed
     * @param list<int>             $arrivedEntryIds
     * @param array<int, int>       $placedStoryByEntry
     * @param array<int, list<int>> $unplacedMembers    story id => members the day window does not place
     */
    private static function group(
        array $headlines,
        array $arrivedEntryIds,
        array $placedStoryByEntry,
        array $unplacedMembers = [],
    ): StoryMatchModel {
        $run = TrendingRuns::buildHeadlineRun(TrendingWindow::Day, $headlines, '2031-05-14 08:00:00');
        $membersByStory = $unplacedMembers;
        foreach ($placedStoryByEntry as $entryId => $storyId) {
            $membersByStory[$storyId][] = $entryId;
        }
        $stored = array_map(
            static fn (int $storyId, array $entryIds): StoredStoryModel => new StoredStoryModel($storyId, $entryIds),
            array_keys($membersByStory),
            array_values($membersByStory),
        );

        return new StoryTickGrouping(TrendingWiring::storyLinks())
            ->group($run, $arrivedEntryIds, $placedStoryByEntry, $stored);
    }

    /** @return list<int> */
    private static function readJoining(StoryAssignmentModel $assignment): array
    {
        return array_map(static fn (StoryMemberModel $member): int => $member->entryId, $assignment->joining());
    }
}
