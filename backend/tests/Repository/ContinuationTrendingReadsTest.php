<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Entity\TrendingStory;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Repository\EntryListRow;
use App\Repository\TrendingEntryRepository;
use App\Repository\TrendingStoryEntryListRepository;
use App\Repository\TrendingStoryFollowRepository;
use App\Repository\TrendingStoryListQuery;
use App\Repository\TrendingStoryRepository;
use App\Service\Curation\Trending\Model\FollowedStoryModel;
use App\Service\Curation\Trending\Model\FollowedStoryRowModel;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\ReaderWindowModel;
use App\Service\Curation\Trending\Model\StoryHeadingModel;
use App\Service\Curation\Trending\Model\StoryHeadlineModel;
use App\Service\Curation\Trending\Model\UnreadMemberModel;
use App\Service\Curation\Trending\Model\WindowRowModel;
use App\Service\Curation\Trending\TrendingStories;
use App\Service\Curation\Trending\TrendingStoryFollowing;
use App\Tests\DbTestCase;
use App\Tests\Support\TrendingFixtures;

final class ContinuationTrendingReadsTest extends DbTestCase
{
    private const string AT = '2031-05-14 12:00:00';

    private const string RISING_SINCE = '2031-05-14 08:30:00';

    private const string SHARED_ARTICLE = 'https://hafen.example.com/streik';

    private TrendingFixtures $fixtures;

    private User $reader;

    private Feed $gamma;

    private Entry $alpha;

    private Entry $beta;

    private Entry $gammaRoot;

    private Entry $gammaContinuation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = new User('continuation-trending@example.com', new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->reader);
        $this->fixtures = (new TrendingFixtures($this->entityManager))->ownedBy($this->reader);
        $this->alpha = $this->fixtures->entry(
            $this->fixtures->feed('alpha'),
            'Alpha: Hafenstreik',
            '2031-05-14 09:00:00',
        );
        $this->beta = $this->fixtures->entry($this->fixtures->feed('beta'), 'Beta: Hafenstreik', '2031-05-14 09:00:00');
        $this->gamma = $this->fixtures->feed('gamma');
        $this->gammaRoot = $this->fixtures->entry($this->gamma, 'Gamma: root', '2031-05-14 08:00:00');
        $this->gammaContinuation = $this->continuing(
            $this->gammaRoot,
            $this->fixtures->entry($this->gamma, 'Gamma: continuation', '2031-05-14 09:30:00'),
        );
    }

    public function testAContinuationAddsNoSourceToTheRanking(): void
    {
        $story = $this->persistStoryWithTheContinuation();

        self::assertSame([[$story->requireId(), 2]], $this->ranked());
    }

    public function testTheStoryPageListsCountsAndMarksTheRootsOnly(): void
    {
        $query = $this->queryFor($this->persistStoryWithTheContinuation());
        $expected = $this->sortedIds([$this->alpha, $this->beta]);
        $unread = $this->entries()->unreadMemberIdsUpTo($query, new \DateTimeImmutable('2031-12-31 00:00:00'));
        sort($unread);

        self::assertSame($expected, $this->listedIds($query));
        self::assertSame(
            [$query->storyId => 2],
            $this->entries()->countMembersByStory($query->userId, [$query->storyId]),
        );
        $sources = $this->entries()->countSourcesAndShares($query, new \DateTimeImmutable(self::RISING_SINCE));
        self::assertSame(2, $sources->outletCount);
        self::assertSame(2, $sources->newSources->count);
        self::assertSame($expected, $unread);
        self::assertSame(
            [$query->storyId => $expected],
            $this->unreadMemberIdsByStory($query->userId, [$query->storyId]),
        );
    }

    public function testANewerContinuationNeitherHeadlinesNorHidesItsRootsHeadline(): void
    {
        $alphaContinuation = $this->continuing(
            $this->alpha,
            $this->fixtures->entry($this->alpha->getFeed(), 'Alpha: continuation', '2031-05-14 11:00:00'),
        );
        $story = $this->fixtures->story(TrendingWindow::Day, self::AT, $this->alpha, $alphaContinuation, $this->beta);

        self::assertSame(['Beta: Hafenstreik', 'Alpha: Hafenstreik'], $this->findHeadlines($story));
    }

    public function testANewerContinuationNeverBecomesTheStorysFallbackTitle(): void
    {
        $alphaContinuation = $this->continuing(
            $this->alpha,
            $this->fixtures->entry($this->alpha->getFeed(), 'Alpha: continuation', '2031-05-14 11:00:00'),
        );
        $story = $this->fixtures->story(TrendingWindow::Day, self::AT, $this->alpha, $alphaContinuation);
        $this->fixtures->follow($this->reader, $story, self::AT);

        self::assertSame('Alpha: Hafenstreik', $this->entries()->findHeading($this->queryFor($story))?->title);
        self::assertSame(['Alpha: Hafenstreik'], $this->followedHeadlines());
    }

    public function testCardHeadlinesLeaveAContinuationsCardOut(): void
    {
        $shown = $this->shareCard(
            $this->fixtures->feed('ann', SocialNetwork::Mastodon),
            'Port strike halts traffic',
            'https://outlet.example/strike',
        );
        $ben = $this->fixtures->feed('ben', SocialNetwork::Mastodon);
        $continued = $this->continuing(
            $this->fixtures->entry($ben, 'Ben', '2031-05-14 07:00:00'),
            $this->shareCard($ben, 'Dockers walk out', 'https://other.example/strike'),
        );
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, self::AT, [
            [$shown, 'outlet.example'],
            [$continued, 'other.example'],
        ]);

        self::assertSame(['Port strike halts traffic'], $this->findHeadlines($story));
    }

    public function testAFollowedStorysNewCountLeavesAJoiningContinuationOut(): void
    {
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $this->alpha);
        $this->fixtures->follow($this->reader, $story, '2031-05-14 10:00:00');
        $this->fixtures->join($story, '2031-05-14 11:00:00', $this->beta, $this->gammaContinuation);

        self::assertSame([1], $this->followedNewCounts());
    }

    public function testTheTitledMemberCountLeavesTheContinuationOut(): void
    {
        $story = $this->persistStoryWithTheContinuation();

        $this->stories()->recordHeading(
            $story->requireId(),
            new StoryHeadingModel('Hafenstreik', null),
            new \DateTimeImmutable(self::AT),
        );

        self::assertEquals(2, $this->entityManager->getConnection()->fetchOne(
            'SELECT llm_title_member_count FROM trending_story WHERE id = ?',
            [$story->requireId()],
        ));
    }

    public function testTheRebuildReadsNoContinuation(): void
    {
        $this->fixtures->flush();
        $trendingEntries = new TrendingEntryRepository($this->entityManager);

        $rows = iterator_to_array(
            $trendingEntries->windowEntries($this->reader->requireId(), new \DateTimeImmutable('2031-05-14 00:00:00')),
            false,
        );

        self::assertSame(
            $this->sortedIds([$this->alpha, $this->beta, $this->gammaRoot]),
            array_map(static fn (WindowRowModel $row): int => $row->entry->id, $rows),
        );
        $activeSince = new \DateTimeImmutable('2031-05-14 09:15:00');
        self::assertSame(0, $trendingEntries->activeFeedCount($this->reader->requireId(), $activeSince));
    }

    public function testAnOlderContinuationOfTheSameArticleNeitherHidesNorDatesAListedRoot(): void
    {
        $olderCopy = $this->continuing(
            $this->gammaRoot,
            $this->fixtures->article($this->gamma, 'Gamma: the article', '2031-05-14 09:40:00', self::SHARED_ARTICLE),
        );
        $delta = $this->fixtures->article(
            $this->fixtures->feed('delta'),
            'Delta: the article',
            '2031-05-14 09:45:00',
            self::SHARED_ARTICLE,
        );
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', $this->alpha, $delta);
        $this->fixtures->join($story, '2031-05-14 11:00:00', $olderCopy);
        $query = $this->queryFor($story);

        self::assertSame($this->sortedIds([$this->alpha, $delta]), $this->listedIds($query));
        self::assertSame(
            2,
            $this->entries()->countSourcesAndShares($query, new \DateTimeImmutable(self::RISING_SINCE))->outletCount,
        );
        self::assertEquals(
            [$delta->requireId() => new \DateTimeImmutable('2031-05-14 10:00:00')],
            $this->entries()->joinedAtByEntry($query, [$delta->requireId()]),
        );
    }

    public function testAViewedContinuationMemberNeitherOpensNorShowsInItsStory(): void
    {
        $story = $this->persistStoryWithTheContinuation();
        $state = new EntryState($this->reader, $this->gammaContinuation);
        $state->markViewed(new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($state);
        $this->entityManager->flush();
        $storyIds = [$story->requireId()];
        $readerId = $this->reader->requireId();

        self::assertSame([], $this->stories()->viewedStoryIds($readerId, TrendingWindow::Day, $storyIds));
        self::assertSame(
            [$story->requireId() => $this->sortedIds([$this->alpha, $this->beta])],
            $this->stories()->shownEntriesByStory(TrendingWindow::Day, $storyIds)->entryIdsByStory(),
        );
    }

    private function continuing(Entry $parent, Entry $continuation): Entry
    {
        $continuation->setParent($parent);
        $this->fixtures->flush();

        return $continuation;
    }

    private function persistStoryWithTheContinuation(): TrendingStory
    {
        return $this->fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $this->alpha,
            $this->beta,
            $this->gammaContinuation,
        );
    }

    private function shareCard(Feed $account, string $cardTitle, string $cardUrl): Entry
    {
        return $this->fixtures->linkShare(
            $account,
            '2031-05-14 08:00:00',
            new LinkCardContent($cardUrl, $cardTitle, null, null, 'Outlet'),
        );
    }

    /** @return list<array{int, int}> each ranked story with its source count */
    private function ranked(): array
    {
        $this->fixtures->flush();

        return array_map(
            static fn (RankedStoryModel $story): array => [$story->storyId, $story->outletCount],
            $this->stories()->rankedForUser(
                new ReaderWindowModel(
                    $this->reader->requireId(),
                    TrendingWindow::Day,
                    2,
                    null,
                    new \DateTimeImmutable('2031-05-14 10:00:00'),
                ),
                TrendingStories::MAX_STORIES,
            ),
        );
    }

    /** @return list<string> */
    private function findHeadlines(TrendingStory $story): array
    {
        $this->fixtures->flush();

        return array_map(
            static fn (StoryHeadlineModel $headline): string => $headline->headline,
            $this->stories()->findMemberHeadlines($story->requireId(), 12),
        );
    }

    /** @return list<?string> */
    private function followedHeadlines(): array
    {
        return array_map(
            static fn (FollowedStoryRowModel $row): ?string => $row->headline,
            $this->follows()->followedBy($this->reader->requireId()),
        );
    }

    /** @return list<int> */
    private function followedNewCounts(): array
    {
        $following = self::getContainer()->get(TrendingStoryFollowing::class);
        self::assertInstanceOf(TrendingStoryFollowing::class, $following);

        return array_map(
            static fn (FollowedStoryModel $story): int => \count($story->newEntryIds),
            $following->followedBy($this->reader->requireId()),
        );
    }

    private function follows(): TrendingStoryFollowRepository
    {
        $follows = self::getContainer()->get(TrendingStoryFollowRepository::class);
        self::assertInstanceOf(TrendingStoryFollowRepository::class, $follows);

        return $follows;
    }

    /** @return list<int> */
    private function listedIds(TrendingStoryListQuery $query): array
    {
        $ids = EntryListRow::collectEntryIds($this->entries()->listMembers($query));
        sort($ids);

        return $ids;
    }

    private function queryFor(TrendingStory $story): TrendingStoryListQuery
    {
        $this->fixtures->flush();

        return new TrendingStoryListQuery($this->reader->requireId(), $story->requireId());
    }

    private function stories(): TrendingStoryRepository
    {
        $stories = $this->entityManager->getRepository(TrendingStory::class);
        self::assertInstanceOf(TrendingStoryRepository::class, $stories);

        return $stories;
    }

    private function entries(): TrendingStoryEntryListRepository
    {
        $entries = self::getContainer()->get(TrendingStoryEntryListRepository::class);
        self::assertInstanceOf(TrendingStoryEntryListRepository::class, $entries);

        return $entries;
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int>
     */
    private function sortedIds(array $entries): array
    {
        $ids = array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
        sort($ids);

        return $ids;
    }

    /**
     * @param list<int> $storyIds
     *
     * @return array<int, list<int>>
     */
    private function unreadMemberIdsByStory(int $userId, array $storyIds): array
    {
        return array_map(
            static fn (array $members): array => array_map(
                static fn (UnreadMemberModel $member): int => $member->entryId,
                $members,
            ),
            $this->entries()->findUnreadMembersByStory($userId, $storyIds),
        );
    }
}
