<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\Subscription;
use App\Entity\TrendingStory;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Repository\EntryListRow;
use App\Repository\TrendingStoryEntryListRepository;
use App\Repository\TrendingStoryListQuery;
use App\Service\Curation\Trending\Exception\TrendingStoryNotFoundException;
use App\Service\Curation\Trending\Model\NewSourcesModel;
use App\Service\Curation\Trending\Model\StoryHeadingModel;
use App\Service\Curation\Trending\Model\StorySourcesModel;
use App\Service\Curation\Trending\Model\UnreadMemberModel;
use App\Tests\DbTestCase;
use App\Tests\Support\LemmyPostEntries;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\TrendingFixtures;

final class TrendingStoryEntryListRepositoryTest extends DbTestCase
{
    use MutesEntries;

    private const string ARTICLE = 'https://news.example/article';
    private const string POST = 'https://social.example/@poster/1';
    private const string OTHER_POST = 'https://social.example/@other/1';
    private const string RISING_SINCE = '2031-05-14 08:30:00';

    private TrendingFixtures $fixtures;
    private TrendingStoryEntryListRepository $entries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new TrendingFixtures($this->entityManager);
        $this->entries = self::getContainer()->get(TrendingStoryEntryListRepository::class);
    }

    public function testStoryCountsAnItemOnce(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-item-once@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        [$localCopy, $allCopy] = $this->persistLocalAndAllCopies($fixtures);
        $story = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $localCopy, $allCopy);
        $query = new TrendingStoryListQuery($reader->requireId(), $story->requireId());

        self::assertSame(
            [$query->storyId => 1],
            $this->entries->countMembersByStory($query->userId, [$query->storyId]),
        );
        self::assertSame(
            [$localCopy->getId()],
            array_map(static fn (EntryListRow $row): ?int => $row->entry->getId(), $this->entries->listMembers($query)),
        );
    }

    public function testAStorysCrossPostGroupListsAsOneRowAndTalliesOnce(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-cross-post@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $leader = $this->persistCrossPost($fixtures, 'games', '2031-05-14 08:00:00');
        $member = $this->persistCrossPost($fixtures, 'retrogaming', '2031-05-14 08:30:00');
        $story = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $leader, $member);
        $query = new TrendingStoryListQuery($reader->requireId(), $story->requireId());

        self::assertSame(
            [$query->storyId => 1],
            $this->entries->countMembersByStory($query->userId, [$query->storyId]),
        );
        self::assertSame(
            [$leader->getId()],
            array_map(static fn (EntryListRow $row): ?int => $row->entry->getId(), $this->entries->listMembers($query)),
        );
    }

    public function testFindsThePlacedPostsThatShareNoArticleByStory(): void
    {
        $fixtures = $this->fixtures->ownedBy($this->fixtures->reader('story-entry-list-posts@example.com'));
        $post = static fn (string $account): Entry => $fixtures->entry(
            $fixtures->feed($account, SocialNetwork::Bluesky),
            'Post',
            '2031-05-14 08:00:00',
        );
        $outletEntry = $fixtures->entry($fixtures->feed('outlet'), 'Article', '2031-05-14 08:00:00');
        $carded = $post('ann');
        $plainPost = $post('ben');
        $reply = $post('cat');
        $reply->setParent($plainPost);
        $story = $fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$outletEntry, 'outlet.example'],
            [$carded, 'other.example'],
            [$plainPost, null],
            [$reply, null],
        ]);
        $weekOnly = $post('dan');
        $fixtures->join($story, '2031-05-14 10:00:00', $weekOnly);
        $fixtures->place(TrendingWindow::Week, $story, $weekOnly);
        $storyId = $story->requireId();

        self::assertSame(
            [$storyId => [$plainPost->requireId()]],
            $this->entries->findPostIdsWithoutArticleByStory(TrendingWindow::Day, [$storyId]),
        );
        self::assertSame([], $this->entries->findPostIdsWithoutArticleByStory(TrendingWindow::Day, []));
    }

    public function testUnreadMembersAreGroupedByTheStoryAskedFor(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-unread@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $feed = $fixtures->feed('alpha');
        $shared = $fixtures->entry($feed, 'In both stories', '2031-05-14 08:00:00');
        $alone = $fixtures->entry($feed, 'In the second story', '2031-05-14 08:10:00');
        $first = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $shared);
        $second = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $shared, $alone);
        $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $alone);

        self::assertSame(
            [
                $first->requireId() => [$shared->requireId()],
                $second->requireId() => [$shared->requireId(), $alone->requireId()],
            ],
            $this->unreadMemberIdsByStory(
                $reader->requireId(),
                [$first->requireId(), $second->requireId()],
            ),
        );
    }

    public function testACopyHidesAnUnreadMemberOnlyInsideItsOwnStory(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-unread-copies@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $shown = $this->copyOf($fixtures->feed('alpha'), 'Shown');
        $copy = $this->copyOf($fixtures->feed('beta'), 'Copy');
        $both = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $shown, $copy);
        $copyOnly = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $copy);

        self::assertSame(
            [$both->requireId() => [$shown->requireId()], $copyOnly->requireId() => [$copy->requireId()]],
            $this->unreadMemberIdsByStory(
                $reader->requireId(),
                [$both->requireId(), $copyOnly->requireId()],
            ),
        );
    }

    public function testTheUnreadMembersAreTheOnesTheStoryPageCounts(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-unread-tally@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $leader = $this->persistCrossPost($fixtures, 'games', '2031-05-14 08:00:00');
        $readSurvivor = $this->copyOf($fixtures->feed('alpha'), 'Read');
        $unsubscribed = $fixtures->entry($fixtures->feedNobodyFollows('gone'), 'Gone', '2031-05-14 08:00:00');
        $story = $fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $leader,
            $this->persistCrossPost($fixtures, 'retrogaming', '2031-05-14 08:30:00'),
            $readSurvivor,
            $this->copyOf($fixtures->feed('beta'), 'Unread copy of a read article'),
            $unsubscribed,
        );
        $this->hideFor($reader, $readSurvivor);
        $query = new TrendingStoryListQuery($reader->requireId(), $story->requireId());

        self::assertSame(
            [$story->requireId() => [$leader->requireId()]],
            $this->unreadMemberIdsByStory($reader->requireId(), [$story->requireId()]),
        );
    }

    public function testUnreadMembersOfNoStoriesAreNone(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-unread-none@example.com');

        self::assertSame([], $this->unreadMemberIdsByStory($reader->requireId(), []));
    }

    public function testCountMembersByStoryMatchesTheStoryPage(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-counts@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $feed = $fixtures->feed('gamma');
        $read = $fixtures->entry($feed, 'Read', '2031-05-14 08:00:00');
        $muted = $fixtures->entry($feed, 'Muted', '2031-05-14 08:00:00');
        $shown = $this->copyOf($fixtures->feed('alpha'), 'Shown');
        $laterCopy = $this->copyOf($fixtures->feed('beta'), 'Copy');
        $large = $fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $read,
            $muted,
            $shown,
            $laterCopy,
            $this->persistCrossPost($fixtures, 'games', '2031-05-14 08:00:00'),
            $this->persistCrossPost($fixtures, 'retrogaming', '2031-05-14 08:30:00'),
            $fixtures->entry($fixtures->feedNobodyFollows('gone'), 'Gone', '2031-05-14 08:00:00'),
        );
        $small = $fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $laterCopy,
            $fixtures->entry($feed, 'Only in the small story', '2031-05-14 08:00:00'),
        );
        $this->hideFor($reader, $read);
        $this->muteEntry($reader, $muted, $this->persistRule($reader, RuleConditionKind::Words, 'muted'));

        $counts = $this->entries->countMembersByStory(
            $reader->requireId(),
            [$large->requireId(), $small->requireId()],
        );

        self::assertEquals([$large->requireId() => 3, $small->requireId() => 2], $counts);
        foreach ($counts as $storyId => $count) {
            $query = new TrendingStoryListQuery($reader->requireId(), $storyId);
            self::assertCount($count, $this->entries->listMembers($query));
        }
    }

    public function testCountMembersByStoryLeavesOutAStoryWithoutAVisibleMember(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-counts-invisible@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $story = $this->storyIn($fixtures, $fixtures->feedNobodyFollows('gone'));

        self::assertSame([], $this->entries->countMembersByStory($reader->requireId(), [$story->requireId()]));
    }

    public function testCountMembersByStoryOfNoStoriesIsEmpty(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-counts-none@example.com');

        self::assertSame([], $this->entries->countMembersByStory($reader->requireId(), []));
    }

    public function testJoinedAtByEntryReadsALaterCrossPost(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-joined-at-cross-post@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $leader = $this->persistCrossPost($fixtures, 'games', '2031-05-14 08:00:00');
        $story = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $leader);
        $member = $this->persistCrossPost($fixtures, 'retrogaming', '2031-05-14 08:30:00');
        $fixtures->join($story, '2031-05-14 10:00:00', $member);

        self::assertEquals(
            [$leader->requireId() => self::at('2031-05-14 10:00:00')],
            $this->joinedAtOf($reader, $story, $leader),
        );
    }

    public function testJoinedAtByEntryReadsACopyOfTheSameItem(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-joined-at-item@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        [$shown, $laterCopy] = $this->persistLocalAndAllCopies($fixtures);
        $story = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $shown);
        $fixtures->join($story, '2031-05-14 10:00:00', $laterCopy);

        self::assertEquals(
            [$shown->requireId() => self::at('2031-05-14 10:00:00')],
            $this->joinedAtOf($reader, $story, $shown),
        );
    }

    public function testJoinedAtByEntryReadsOnlyCopiesTheReaderSees(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-joined-at@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $shown = $this->copyOf($fixtures->feed('alpha'), 'Shown');
        $story = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $shown);
        $fixtures->join($story, '2031-05-14 10:00:00', $this->copyOf($fixtures->feed('beta'), 'Visible copy'));
        $unfollowed = $fixtures->feedNobodyFollows('unfollowed');
        $fixtures->join($story, '2031-05-14 11:00:00', $this->copyOf($unfollowed, 'Copy of a feed no longer followed'));

        self::assertEquals(
            [$shown->requireId() => self::at('2031-05-14 10:00:00')],
            $this->joinedAtOf($reader, $story, $shown),
        );
    }

    public function testJoinedAtByEntryReadsACopyInAFeedSwitchedOutAfterTheBuild(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-joined-at-switched@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $shown = $this->copyOf($fixtures->feed('alpha'), 'Shown');
        $story = $fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $shown);
        $switchedOut = $fixtures->feed('switched-out');
        $fixtures->join($story, '2031-05-14 11:00:00', $this->copyOf($switchedOut, 'Switched out later'));

        $this->switchOutOfTrending($reader, $switchedOut);

        self::assertEquals(
            [$shown->requireId() => self::at('2031-05-14 11:00:00')],
            $this->joinedAtOf($reader, $story, $shown),
        );
    }

    public function testJoinedAtByEntryReadsNothingForNoEntries(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-joined-at-none@example.com');

        self::assertSame([], $this->entries->joinedAtByEntry(new TrendingStoryListQuery($reader->requireId(), 1), []));
    }

    public function testHeadingOfPrefersTheLlmTitleThenTheFallback(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-title@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $written = $this->storyIn($fixtures, $fixtures->feed('written'));
        $fallenBack = $this->storyIn($fixtures, $fixtures->feed('fallen-back'));
        $this->fixtures->storeTitles(
            $written,
            'Hafenstreik in Hamburg',
            'Hafenarbeiter in Hamburg streiken',
            'Die Arbeit ruht.',
        );
        $this->fixtures->storeTitles($fallenBack, 'Hafenstreik in Hamburg', null);

        self::assertEquals(
            new StoryHeadingModel('Hafenarbeiter in Hamburg streiken', 'Die Arbeit ruht.'),
            $this->headingOf($reader, $written),
        );
        self::assertEquals(
            new StoryHeadingModel('Hafenstreik in Hamburg', null),
            $this->headingOf($reader, $fallenBack),
        );
    }

    public function testTheHeadingOfAStoryWithoutStoredTitlesHasNoSynopsis(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-heading-untitled@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $story = $this->storyIn($fixtures, $fixtures->feed('untitled'));

        self::assertEquals(new StoryHeadingModel('Member', null), $this->headingOf($reader, $story));
    }

    public function testAStoryWithoutStoredTitlesIsTitledByItsNewestSubscribedArticle(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-title-headline@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $story = $fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $fixtures->entry($fixtures->feed('older'), 'Hafenstreik', '2031-05-14 08:00:00'),
            $fixtures->entry($fixtures->feed('newer'), 'Neue Gespräche', '2031-05-14 09:00:00'),
            $fixtures->entry($fixtures->feed('post', SocialNetwork::Mastodon), 'A newer post', '2031-05-14 09:30:00'),
            $fixtures->entry($fixtures->feedNobodyFollows('unsubscribed'), 'Not subscribed', '2031-05-14 09:45:00'),
        );

        self::assertSame('Neue Gespräche', $this->headingOf($reader, $story)?->title);
    }

    public function testTheHeadingOfAStoryWithNoTitleAnywhereIsNull(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-heading-titleless@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $story = $this->storyIn($fixtures, $fixtures->feedNobodyFollows('unsubscribed-only'));

        self::assertNull($this->headingOf($reader, $story));
    }

    public function testHeadingOfReadsNothingFromAnotherUsersStory(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-title-owner@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $story = $this->storyIn($fixtures, $fixtures->feed('owned'));
        $other = $this->fixtures->reader('story-entry-list-title-other@example.com');

        self::assertNull($this->headingOf($other, $story));
    }

    public function testRequireLifespanReadsTheStoredFirstAndLastJoin(): void
    {
        $reader = $this->fixtures->reader('story-lifespan-owner@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $story = $this->storyIn($fixtures, $fixtures->feed('owned'));
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE trending_story SET first_joined_at = ?, last_joined_at = ? WHERE id = ?',
            ['2031-05-14 08:00:00', '2031-05-14 11:00:00', $story->requireId()],
        );

        $lifespan = $this->entries->requireLifespan(
            new TrendingStoryListQuery($reader->requireId(), $story->requireId()),
        );

        self::assertEquals(new \DateTimeImmutable('2031-05-14 08:00:00'), $lifespan->createdAt);
        self::assertEquals(new \DateTimeImmutable('2031-05-14 11:00:00'), $lifespan->lastAddedAt);
    }

    public function testRequireLifespanThrowsForAMissingStory(): void
    {
        $reader = $this->fixtures->reader('story-lifespan-missing@example.com');

        $this->expectException(TrendingStoryNotFoundException::class);

        $this->entries->requireLifespan(new TrendingStoryListQuery($reader->requireId(), 999999));
    }

    public function testRequireLifespanThrowsForAnotherUsersStory(): void
    {
        $reader = $this->fixtures->reader('story-lifespan-owner2@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $story = $this->storyIn($fixtures, $fixtures->feed('owned'));
        $other = $this->fixtures->reader('story-lifespan-other@example.com');

        $this->expectException(TrendingStoryNotFoundException::class);

        $this->entries->requireLifespan(new TrendingStoryListQuery($other->requireId(), $story->requireId()));
    }

    public function testAStorysSourcesAndSharesCountEveryMemberPlacedOrNot(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-sources@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $story = $fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$fixtures->entry($fixtures->feed('alpha'), 'Article', '2031-05-14 08:00:00'), 'alpha.example'],
            [$fixtures->entry($fixtures->feed('beta'), 'Article', '2031-05-14 08:00:00'), 'beta.example'],
            [$this->postIn($fixtures, 'home', self::POST), 'shared.example'],
            [$this->postIn($fixtures, 'discover', self::POST), 'shared.example'],
            [$this->postIn($fixtures, 'local', self::OTHER_POST), 'other.example'],
        ]);
        $fixtures->join(
            $story,
            '2031-05-14 11:00:00',
            $fixtures->entry($fixtures->feed('gamma'), 'Joined late', '2031-05-14 10:30:00'),
        );

        $sources = $this->countSources($reader, $story);

        self::assertSame([5, 2], [$sources->outletCount, $sources->shareCount]);
    }

    public function testAStorysFeedsOfOneSiteCountAsOneSource(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-sources-site@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $story = $fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$fixtures->entry($fixtures->feed('main'), 'Article', '2031-05-14 08:00:00'), 'example-broadcaster.de'],
            [$fixtures->entry($fixtures->feed('news'), 'Article', '2031-05-14 08:00:00'), 'example-broadcaster.de'],
            [$fixtures->entry($fixtures->feed('paper'), 'Article', '2031-05-14 08:00:00'), 'other-paper.de'],
        ]);

        $sources = $this->countSources($reader, $story);

        self::assertSame([2, 0], [$sources->outletCount, $sources->shareCount]);
    }

    public function testAnUnplacedEarlierCopyOfAnArticleHidesTheLaterCopyFromTheSourcesOnly(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-sources-copy@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $earlier = $fixtures->article($fixtures->feed('alpha'), 'Copy', '2031-05-14 08:00:00', self::ARTICLE);
        $later = $fixtures->article($fixtures->feed('beta'), 'Copy', '2031-05-14 09:00:00', self::ARTICLE);
        $story = $fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $later,
            $fixtures->entry($fixtures->feed('gamma'), 'Other', '2031-05-14 09:00:00'),
        );
        $fixtures->join($story, '2031-05-14 11:00:00', $earlier);

        $sources = $this->countSources($reader, $story);

        self::assertSame([2, 0], [$sources->outletCount, $sources->shareCount]);
        self::assertSame(2, $sources->newSources->count);
    }

    public function testAStorysNewSourcesAreThoseFirstPlacedInTheDayWindowSinceTheRise(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-new-sources@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $settled = $fixtures->feed('settled');
        $story = $fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $fixtures->entry($fixtures->feed('at-the-rise'), 'New', self::RISING_SINCE),
            $fixtures->entry($fixtures->feed('after-the-rise'), 'New', '2031-05-14 09:00:00'),
            $fixtures->entry($settled, 'Before', '2031-05-14 08:29:59'),
            $fixtures->entry($settled, 'Again', '2031-05-14 09:00:00'),
        );
        $unplaced = $fixtures->entry($fixtures->feed('unplaced'), 'Unplaced', '2031-05-14 09:30:00');
        $inTheWeekOnly = $fixtures->entry($fixtures->feed('week'), 'Week', '2031-05-14 09:30:00');
        $fixtures->join($story, '2031-05-14 10:00:00', $unplaced, $inTheWeekOnly);
        $fixtures->place(TrendingWindow::Week, $story, $inTheWeekOnly);

        self::assertEquals(
            new NewSourcesModel(2, new \DateTimeImmutable(self::RISING_SINCE)),
            $this->countSources($reader, $story)->newSources,
        );
    }

    public function testCopiesOfOneArticleAreOneNewSource(): void
    {
        $reader = $this->fixtures->reader('story-entry-list-new-sources-copies@example.com');
        $fixtures = $this->fixtures->ownedBy($reader);
        $story = $fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 10:00:00',
            $fixtures->article($fixtures->feed('alpha'), 'Copy', '2031-05-14 09:00:00', self::ARTICLE),
            $fixtures->article($fixtures->feed('beta'), 'Copy', '2031-05-14 09:00:00', self::ARTICLE),
        );

        self::assertSame(1, $this->countSources($reader, $story)->newSources->count);
    }

    private function countSources(User $reader, TrendingStory $story): StorySourcesModel
    {
        return $this->entries->countSourcesAndShares(
            new TrendingStoryListQuery($reader->requireId(), $story->requireId()),
            new \DateTimeImmutable(self::RISING_SINCE),
        );
    }

    private function storyIn(TrendingFixtures $fixtures, Feed $feed): TrendingStory
    {
        return $fixtures->story(
            TrendingWindow::Day,
            '2031-05-14 09:00:00',
            $fixtures->entry($feed, 'Member', '2031-05-14 09:00:00'),
        );
    }

    private function headingOf(User $reader, TrendingStory $story): ?StoryHeadingModel
    {
        return $this->entries->findHeading(new TrendingStoryListQuery($reader->requireId(), $story->requireId()));
    }

    /** @return array<int, \DateTimeImmutable> */
    private function joinedAtOf(User $reader, TrendingStory $story, Entry $entry): array
    {
        return $this->entries->joinedAtByEntry(
            new TrendingStoryListQuery($reader->requireId(), $story->requireId()),
            [$entry->requireId()],
        );
    }

    /** @return array{Entry, Entry} */
    private function persistLocalAndAllCopies(TrendingFixtures $fixtures): array
    {
        return LemmyPostEntries::persistCopies(
            $this->entityManager,
            $fixtures->feed('local', SocialNetwork::Lemmy),
            $fixtures->feed('all', SocialNetwork::Lemmy),
        );
    }

    private function persistCrossPost(TrendingFixtures $fixtures, string $community, string $publishedAt): Entry
    {
        $page = 'https://lemmy.example/post/' . $community;
        $post = LemmyPostEntries::persistPost(
            $this->entityManager,
            $fixtures->feed($community, SocialNetwork::Lemmy),
            $page,
            $publishedAt,
        );
        $post->getCanonicalItem()?->recordCrossPostHash('cross-post-hash');

        return $post;
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }

    /** A post by the account its URL names, in the named Mastodon timeline the reader follows. */
    private function postIn(TrendingFixtures $fixtures, string $timeline, string $postUrl): Entry
    {
        $post = $fixtures->article(
            $fixtures->feed($timeline, SocialNetwork::Mastodon),
            'Post',
            '2031-05-14 09:00:00',
            $postUrl,
        );
        $post->setAuthor(new EntryAuthor('Poster', \dirname($postUrl)));

        return $post;
    }

    private function copyOf(Feed $feed, string $title): Entry
    {
        return $this->fixtures->article($feed, $title, '2031-05-14 08:00:00', self::ARTICLE);
    }

    private function hideFor(User $reader, Entry $entry): void
    {
        $state = new EntryState($reader, $entry);
        $state->hide(new \DateTimeImmutable('2031-05-14 10:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }

    private function switchOutOfTrending(User $user, Feed $feed): void
    {
        $subscription = $this->entityManager->getRepository(Subscription::class)
            ->findOneBy(['user' => $user, 'feed' => $feed]);
        self::assertInstanceOf(Subscription::class, $subscription);
        $subscription->changeInclusions(new InclusionChange(trending: false));
        $this->entityManager->flush();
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
            $this->entries->findUnreadMembersByStory($userId, $storyIds),
        );
    }
}
