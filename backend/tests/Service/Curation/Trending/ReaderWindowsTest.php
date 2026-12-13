<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\TrendingSnapshot;
use App\Entity\TrendingStory;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\ReaderWindows;
use App\Tests\DbTestCase;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingWiring;
use Symfony\Component\Clock\MockClock;

final class ReaderWindowsTest extends DbTestCase
{
    private const int SNAPSHOT_ACTIVE_FEEDS = 200;

    private TrendingFixtures $fixtures;
    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = (new TrendingFixtures($this->entityManager))->reader('reader-windows@example.com');
        $this->fixtures = (new TrendingFixtures($this->entityManager))->ownedBy($this->reader);
    }

    public function testRelaxedMinimumUsesTheSnapshotsActiveFeedCount(): void
    {
        $minimum = TrendingWindow::Day->computeMinimumOutlets(self::SNAPSHOT_ACTIVE_FEEDS);
        $feeds = array_map(
            fn (int $index): Feed => $this->fixtures->feed('outlet-' . $index),
            range(1, $minimum),
        );
        for ($story = 0; $story < TrendingWindow::STORIES_WORTH_SHOWING; ++$story) {
            $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', ...array_map(
                fn (Feed $feed): Entry => $this->fixtures->entry($feed, 'Story entry', '2031-05-14 09:00:00'),
                $feeds,
            ));
        }
        $this->entityManager->persist(new TrendingSnapshot(
            $this->reader,
            TrendingWindow::Day,
            new \DateTimeImmutable('2031-05-14 10:00:00'),
            100,
            self::SNAPSHOT_ACTIVE_FEEDS,
            TrendingWindow::STORIES_WORTH_SHOWING,
            5,
            1_000,
        ));
        $this->entityManager->flush();

        self::assertGreaterThan(TrendingWindow::Day->minSubscribedFeeds(), $minimum);
        $reader = $this->readerWindows()->loadWindow($this->reader->requireId(), TrendingWindow::Day);
        self::assertSame($minimum, $reader->minimumOutlets);
    }

    public function testTheTopStoriesByCoverageShowEvenWhenASharedStoryBelowThemSumsHigher(): void
    {
        $widest = $this->storyOfSites(1, ['one.example', 'two.example', 'three.example'], 0);
        $shared = [];
        for ($index = 2; $index <= TrendingWindow::STORIES_WORTH_SHOWING; ++$index) {
            $shared[] = $this->storyOfSites($index, ['one.example', 'two.example'], 4);
        }
        $this->persistSnapshot();

        $shown = $this->readerWindows()->shownStories($this->reader->requireId(), TrendingWindow::Day);

        $minimum = TrendingWindow::Day->computeMinimumOutlets(self::SNAPSHOT_ACTIVE_FEEDS);
        self::assertGreaterThan(3, $minimum);
        self::assertSame(
            [$widest->requireId(), ...array_map(static fn ($story): int => $story->requireId(), $shared)],
            array_map(static fn ($story): int => $story->storyId, $shown),
        );
    }

    public function testARisingStoryShowsBelowTheRelaxedMinimum(): void
    {
        $minimum = TrendingWindow::Day->computeMinimumOutlets(self::SNAPSHOT_ACTIVE_FEEDS);
        self::assertGreaterThan(3, $minimum);
        $old = $this->persistStoriesWorthShowing($minimum);
        $rising = $this->storyOfSites(9, $this->sitesNamed(TrendingWindow::RISING_SOURCES), 0, '2031-05-14 11:00:00');
        $this->persistSnapshot();

        self::assertSame([$rising->requireId(), ...$old], $this->shownStoryIds());
    }

    public function testARisingStoryDoesNotLowerTheMinimumForTheRest(): void
    {
        $minimum = TrendingWindow::Day->computeMinimumOutlets(self::SNAPSHOT_ACTIVE_FEEDS);
        $this->persistStoriesWorthShowing($minimum);
        $rising = $this->storyOfSites(9, $this->sitesNamed(TrendingWindow::RISING_SOURCES), 0, '2031-05-14 11:00:00');
        $oldSmall = $this->storyOfSites(10, $this->sitesNamed(TrendingWindow::RISING_SOURCES), 0);
        $this->persistSnapshot();

        $window = $this->readerWindows()->loadWindow($this->reader->requireId(), TrendingWindow::Day);

        self::assertSame($minimum, $window->minimumOutlets);
        $shownIds = $this->shownStoryIds();
        self::assertContains($rising->requireId(), $shownIds);
        self::assertNotContains($oldSmall->requireId(), $shownIds);
    }

    /** @return list<int> */
    public function testTheShownStoriesStayAListWhenAStoryAboveTheLastIsHidden(): void
    {
        $minimum = TrendingWindow::Day->computeMinimumOutlets(self::SNAPSHOT_ACTIVE_FEEDS);
        $worthShowing = $this->persistStoriesWorthShowing($minimum);
        $this->storyOfSites(6, $this->sitesNamed($minimum - 1), 0);
        $shared = $this->storyOfSites(7, $this->sitesNamed(3), $minimum - 3);
        $this->persistSnapshot();

        self::assertSame([...$worthShowing, $shared->requireId()], $this->shownStoryIds());
    }

    private function persistStoriesWorthShowing(int $minimum): array
    {
        $storyIds = [];
        for ($index = 1; $index <= TrendingWindow::STORIES_WORTH_SHOWING; ++$index) {
            $storyIds[] = $this->storyOfSites($index, $this->sitesNamed($minimum), 0)->requireId();
        }

        return $storyIds;
    }

    /** @return list<int> */
    private function shownStoryIds(): array
    {
        $shown = $this->readerWindows()->shownStories($this->reader->requireId(), TrendingWindow::Day);

        return array_map(static fn ($story): int => $story->storyId, $shown);
    }

    /** @return list<string> */
    private function sitesNamed(int $count): array
    {
        return array_map(static fn (int $index): string => \sprintf('site-%d.example', $index), range(1, $count));
    }

    /**
     * @param list<string> $sites one article feed each
     */
    private function storyOfSites(
        int $number,
        array $sites,
        int $sharingAccounts,
        string $entryAt = '2031-05-14 09:00:00',
    ): TrendingStory {
        $members = [];
        foreach ($sites as $index => $site) {
            $feed = $this->fixtures->feed(\sprintf('story-%d-article-%d', $number, $index));
            $members[] = [$this->fixtures->entry($feed, 'Story entry', $entryAt), $site];
        }
        for ($account = 0; $account < $sharingAccounts; ++$account) {
            $feed = $this->fixtures->feed(\sprintf('story-%d-account-%d', $number, $account), SocialNetwork::Mastodon);
            $members[] = [$this->fixtures->entry($feed, 'Shared', $entryAt), $sites[0]];
        }

        $lastSeen = \sprintf('2031-05-14 %02d:00:00', 12 - $number);

        return $this->fixtures->storyOfSites(TrendingWindow::Day, $lastSeen, $members);
    }

    private function persistSnapshot(): void
    {
        $this->entityManager->persist(new TrendingSnapshot(
            $this->reader,
            TrendingWindow::Day,
            new \DateTimeImmutable('2031-05-14 10:00:00'),
            100,
            self::SNAPSHOT_ACTIVE_FEEDS,
            TrendingWindow::STORIES_WORTH_SHOWING,
            5,
            1_000,
        ));
        $this->entityManager->flush();
    }

    private function readerWindows(): ReaderWindows
    {
        return TrendingWiring::readerWindows($this->entityManager, new MockClock('2031-05-14 12:00:00', 'UTC'));
    }
}
