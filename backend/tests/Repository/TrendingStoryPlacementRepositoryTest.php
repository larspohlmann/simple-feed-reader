<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\User;
use App\Enum\TrendingWindow;
use App\Repository\TrendingStoryPlacementRepository;
use App\Service\Curation\Trending\Model\StoryBuildModel;
use App\Tests\DbTestCase;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingWiring;

final class TrendingStoryPlacementRepositoryTest extends DbTestCase
{
    private const string BUILT_AT = '2031-05-14 12:00:00';

    private TrendingFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new TrendingFixtures($this->entityManager);
    }

    public function testPlacingAWindowWritesItsRowsAndLeavesTheOtherWindow(): void
    {
        [$one, $two] = $this->entries(2);
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $one, $two);

        $written = $this->placements()->place(
            $this->build(TrendingWindow::Week),
            [$one->requireId() => $story->requireId()],
        );

        self::assertSame(1, $written);
        self::assertSame([$one->requireId()], $this->placedEntries(TrendingWindow::Week, $story->requireId()));
        self::assertSame(
            [$one->requireId(), $two->requireId()],
            $this->placedEntries(TrendingWindow::Day, $story->requireId()),
        );
    }

    public function testPlacingTheSamePlacementAgainWritesNothing(): void
    {
        [$one, $two] = $this->entries(2);
        $story = $this->fixtures->story(TrendingWindow::Week, '2031-05-14 10:00:00', $one, $two);
        $placement = [$one->requireId() => $story->requireId(), $two->requireId() => $story->requireId()];
        $this->placements()->place($this->build(TrendingWindow::Day), $placement);

        self::assertSame(0, $this->placements()->place($this->build(TrendingWindow::Day), $placement));
        self::assertSame(
            [$one->requireId(), $two->requireId()],
            $this->placedEntries(TrendingWindow::Day, $story->requireId()),
        );
    }

    public function testPlacingMovesAnEntryToItsNewStoryAndDropsOneNoLongerGrouped(): void
    {
        [$one, $two, $three] = $this->entries(3);
        $first = $this->fixtures->story(TrendingWindow::Week, '2031-05-14 10:00:00', $one, $two);
        $second = $this->fixtures->story(TrendingWindow::Week, '2031-05-14 10:00:00', $three);
        $this->fixtures->join($second, '2031-05-14 11:00:00', $two);

        $written = $this->placements()->place(
            $this->build(TrendingWindow::Week),
            [$one->requireId() => $first->requireId(), $two->requireId() => $second->requireId()],
        );

        self::assertSame(2, $written);
        self::assertSame([$one->requireId()], $this->placedEntries(TrendingWindow::Week, $first->requireId()));
        self::assertSame([$two->requireId()], $this->placedEntries(TrendingWindow::Week, $second->requireId()));
    }

    public function testClearingAWindowsPlacementLeavesTheOtherWindow(): void
    {
        [$one, $two] = $this->entries(2);
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $one, $two);
        $this->fixtures->place(TrendingWindow::Week, $story, $one);

        $this->placements()->place($this->build(TrendingWindow::Day), []);

        self::assertSame([], $this->placedEntries(TrendingWindow::Day, $story->requireId()));
        self::assertSame([$one->requireId()], $this->placedEntries(TrendingWindow::Week, $story->requireId()));
    }

    public function testClearingTheWeekLeavesTheDay(): void
    {
        [$one] = $this->entries(1);
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $one);
        $this->fixtures->place(TrendingWindow::Week, $story, $one);

        $this->placements()->place($this->build(TrendingWindow::Week), []);

        self::assertSame([$one->requireId()], $this->placedEntries(TrendingWindow::Day, $story->requireId()));
        self::assertSame([], $this->placedEntries(TrendingWindow::Week, $story->requireId()));
    }

    public function testClearingOneUsersWindowLeavesAnotherUsersPlacementOfTheSameEntries(): void
    {
        [$one, $two] = $this->entries(2);
        $story = $this->fixtures->story(TrendingWindow::Week, '2031-05-14 10:00:00', $one, $two);
        $other = $this->fixtures->reader('other@example.com');
        $this->fixtures->storyOf($other, TrendingWindow::Week, '2031-05-14 10:00:00', $one, $two);

        $written = $this->placements()->place(self::buildFor($other, TrendingWindow::Week), []);

        self::assertSame(2, $written);
        self::assertSame(
            [$one->requireId(), $two->requireId()],
            $this->placedEntries(TrendingWindow::Week, $story->requireId()),
        );
        self::assertSame(2, $this->placedCount());
    }

    public function testAReaderWithNothingPlacedCountsNoOtherReadersPlacementAsChanged(): void
    {
        [$one] = $this->entries(1);
        $this->fixtures->story(TrendingWindow::Week, '2031-05-14 10:00:00', $one);
        $other = $this->fixtures->reader('other@example.com');

        self::assertSame(0, $this->placements()->place(self::buildFor($other, TrendingWindow::Week), []));
    }

    public function testPlacingUnplacedEntriesLeavesPlacedOnesWhereTheyAre(): void
    {
        [$placed, $unplaced, $other] = $this->entries(3);
        $first = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $placed);
        $second = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $other);

        $inserted = $this->placements()->placeUnplaced(
            $this->build(TrendingWindow::Day),
            [$placed->requireId() => $second->requireId(), $unplaced->requireId() => $second->requireId()],
            $this->placements()->findPlacedStories($this->build(TrendingWindow::Day)),
        );

        self::assertSame(1, $inserted);
        $stories = $this->placements()->findPlacedStories($this->build(TrendingWindow::Day));
        ksort($stories);
        self::assertSame(
            [
                $placed->requireId() => $first->requireId(),
                $unplaced->requireId() => $second->requireId(),
                $other->requireId() => $second->requireId(),
            ],
            $stories,
        );
    }

    public function testUnplacingOutsideRemovesOnlyEntriesOlderThanTheWindow(): void
    {
        $feed = $this->fixtures->feed('unplace');
        $before = $this->fixtures->entry($feed, 'Before', '2031-05-13 11:59:59');
        $atStart = $this->fixtures->entry($feed, 'At start', '2031-05-13 12:00:00');
        $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $before, $atStart);

        $removed = $this->placements()->unplaceOutside($this->build(TrendingWindow::Day));

        self::assertSame(1, $removed);
        self::assertSame(
            [$atStart->requireId()],
            array_keys($this->placements()->findPlacedStories($this->build(TrendingWindow::Day))),
        );
    }

    public function testUnplacingOutsideLeavesOtherReadersAndTheWeekAlone(): void
    {
        $feed = $this->fixtures->feed('unplace-others');
        $old = $this->fixtures->entry($feed, 'Old', '2031-05-13 11:59:59');
        $dayStory = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $old);
        $this->fixtures->place(TrendingWindow::Week, $dayStory, $old);
        $this->fixtures->storyOf(
            $this->fixtures->reader('other@example.com'),
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $old,
        );

        $removed = $this->placements()->unplaceOutside($this->build(TrendingWindow::Day));

        self::assertSame(1, $removed);
        self::assertSame(2, $this->placedCount());
        self::assertSame(
            [$old->requireId() => $dayStory->requireId()],
            $this->placements()->findPlacedStories($this->build(TrendingWindow::Week)),
        );
    }

    private function placements(): TrendingStoryPlacementRepository
    {
        return TrendingWiring::placements($this->entityManager);
    }

    private function build(TrendingWindow $window): StoryBuildModel
    {
        return self::buildFor($this->fixtures->owner(), $window);
    }

    private static function buildFor(User $user, TrendingWindow $window): StoryBuildModel
    {
        $builtAt = new \DateTimeImmutable(self::BUILT_AT, new \DateTimeZone('UTC'));

        return new StoryBuildModel($user->requireId(), $window, $window->startBefore($builtAt), $builtAt);
    }

    /** @return list<Entry> */
    private function entries(int $count): array
    {
        $feed = $this->fixtures->feed('placement');
        $entries = [];
        for ($index = 0; $index < $count; ++$index) {
            $entries[] = $this->fixtures->entry($feed, 'Entry ' . $index, '2031-05-14 08:00:00');
        }
        $this->fixtures->flush();

        return $entries;
    }

    /** @return list<int> */
    private function placedEntries(TrendingWindow $window, int $storyId): array
    {
        /** @var list<int|string> $entryIds */
        $entryIds = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT entry_id FROM trending_story_placement WHERE time_window = ? AND story_id = ? ORDER BY entry_id',
            [$window->value, $storyId],
        );

        return array_map(intval(...), $entryIds);
    }

    private function placedCount(): int
    {
        /** @var int|string $count */
        $count = $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM trending_story_placement');

        return (int) $count;
    }
}
