<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\LinkCardContent;
use App\Entity\Rule;
use App\Entity\TrendingStory;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\RuleConditionKind;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Enum\VoteScore;
use App\Repository\EntryListRow;
use App\Repository\TrendingStoryEntryListRepository;
use App\Repository\TrendingStoryListQuery;
use App\Repository\TrendingStoryRepository;
use App\Service\Curation\Trending\Model\FollowedStoryModel;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\ReaderWindowModel;
use App\Service\Curation\Trending\Model\StoryHeadlineModel;
use App\Service\Curation\Trending\Model\StorySourcesModel;
use App\Service\Curation\Trending\Model\UnreadMemberModel;
use App\Service\Curation\Trending\TrendingStories;
use App\Service\Curation\Trending\TrendingStoryFollowing;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryShareFixtures;
use App\Tests\Support\LikedPostFixtures;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\StateMarks;
use App\Tests\Support\TrendingFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

final class MutedEntryTrendingReadsTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;

    private const string AT = '2031-05-14 12:00:00';
    private const string RISING_SINCE = '2031-05-14 08:30:00';

    private TrendingFixtures $fixtures;

    private User $reader;

    private Rule $rule;

    /** @var list<Entry> one member in each of three article feeds the reader follows */
    private array $members;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = new User('muted-trending@example.com', new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->reader);
        $this->fixtures = (new TrendingFixtures($this->entityManager))->ownedBy($this->reader);
        $this->rule = $this->persistRule($this->reader, RuleConditionKind::Words, 'hafenstreik');
        $this->members = array_map(
            fn (string $outlet): Entry => $this->fixtures->entry(
                $this->fixtures->feed($outlet),
                'Hafenstreik in Hamburg',
                '2031-05-14 09:00:00',
            ),
            ['alpha', 'beta', 'gamma'],
        );
        $this->fixtures->flush();
    }

    public function testAStoryCountsOnlyUnmutedSources(): void
    {
        $story = $this->persistStoryWithTheMembers();
        $this->muteEntry($this->reader, $this->members[2], $this->rule);

        self::assertSame([[$story->requireId(), 2]], $this->ranked());
    }

    public function testAStoryWhoseMembersAreAllMutedIsNotShown(): void
    {
        $this->persistStoryWithTheMembers();
        foreach ($this->members as $member) {
            $this->muteEntry($this->reader, $member, $this->rule);
        }

        self::assertSame([], $this->ranked());
    }

    public function testAStarredMutedMemberStillCounts(): void
    {
        $story = $this->persistStoryWithTheMembers();
        $this->muteEntry($this->reader, $this->members[2], $this->rule);
        $this->persistState($this->reader, $this->members[2], StateMarks::markFavorite(...));

        self::assertSame([[$story->requireId(), 3]], $this->ranked());
    }

    #[DataProvider('exemptions')]
    public function testEachExemptionKeepsAMutedMemberCounted(string $exemption): void
    {
        $story = $this->persistStoryWithTheMembers();
        $exempt = $this->members[2];
        $this->muteEntry($this->reader, $exempt, $this->rule);
        match ($exemption) {
            'kept' => $this->persistState($this->reader, $exempt, StateMarks::markKept(...)),
            'local like' => $this->persistState(
                $this->reader,
                $exempt,
                static fn (EntryState $state): EntryState => StateMarks::markLiked(
                    $state,
                    new \DateTimeImmutable(self::AT),
                ),
            ),
            'network like' => $this->likeOnTheNetwork($exempt),
            'Lemmy up-vote' => $this->vote($exempt, VoteScore::Up),
            'shared' => $this->share($exempt),
            'labelled' => $this->label($this->reader, $exempt),
            default => self::fail('No such exemption: ' . $exemption),
        };

        self::assertSame([[$story->requireId(), 3]], $this->ranked());
    }

    /** @return iterable<string, array{string}> */
    public static function exemptions(): iterable
    {
        foreach (['kept', 'local like', 'network like', 'Lemmy up-vote', 'shared', 'labelled'] as $name) {
            yield $name => [$name];
        }
    }

    public function testADownVoteDoesNotExempt(): void
    {
        $story = $this->persistStoryWithTheMembers();
        $this->muteEntry($this->reader, $this->members[2], $this->rule);
        $this->vote($this->members[2], VoteScore::Down);

        self::assertSame([[$story->requireId(), 2]], $this->ranked());
    }

    public function testAnotherReadersLabelDoesNotExempt(): void
    {
        $story = $this->persistStoryWithTheMembers();
        $this->muteEntry($this->reader, $this->members[2], $this->rule);
        $this->label($this->fixtures->reader('muted-trending-labeller@example.com'), $this->members[2]);

        self::assertSame([[$story->requireId(), 2]], $this->ranked());
    }

    public function testAnotherReadersMuteLeavesTheStoryWhole(): void
    {
        $story = $this->persistStoryWithTheMembers();
        $other = $this->fixtures->reader('muted-trending-other@example.com');
        $this->muteEntry($other, $this->members[2], $this->persistRule($other, RuleConditionKind::Words, 'hamburg'));

        self::assertSame([[$story->requireId(), 3]], $this->ranked());
        self::assertSame(3, $this->countSources($story)->outletCount);
    }

    public function testTheStoryListAndTallyHideMutedMembers(): void
    {
        $story = $this->persistStoryWithTheMembers();
        $this->muteEntry($this->reader, $this->members[2], $this->rule);
        $query = $this->queryFor($story);

        self::assertSame(
            $this->sortedIds([$this->members[0], $this->members[1]]),
            $this->sortedIds(array_map(
                static fn (EntryListRow $row): Entry => $row->entry,
                $this->entries()->listMembers($query),
            )),
        );
        self::assertSame(
            [$query->storyId => 2],
            $this->entries()->countMembersByStory($query->userId, [$query->storyId]),
        );
        self::assertSame(
            [$story->requireId() => $this->sortedIds([$this->members[0], $this->members[1]])],
            $this->unreadMemberIdsByStory($this->reader->requireId(), [$story->requireId()]),
        );
    }

    public function testTheStorysSourcesLeaveMutedMembersOut(): void
    {
        $story = $this->persistStoryWithTheMembers();
        $this->muteEntry($this->reader, $this->members[2], $this->rule);

        $sources = $this->countSources($story);
        self::assertSame(2, $sources->outletCount);
        self::assertSame(2, $sources->newSources->count);
    }

    public function testMarkingTheStoryReadLeavesAMutedMemberUnread(): void
    {
        $story = $this->persistStoryWithTheMembers();
        $this->muteEntry($this->reader, $this->members[2], $this->rule);

        $unread = $this->entries()->unreadMemberIdsUpTo(
            $this->queryFor($story),
            new \DateTimeImmutable('2031-12-31 00:00:00'),
        );
        sort($unread);

        self::assertSame($this->sortedIds([$this->members[0], $this->members[1]]), $unread);
    }

    public function testMemberHeadlinesTakeEachOutletsNewestUnmutedHeadline(): void
    {
        $delta = $this->fixtures->feed('delta');
        $members = [
            $this->fixtures->entry($delta, 'Delta: older', '2031-05-14 08:00:00'),
            $this->fixtures->entry($delta, 'Delta: newest, muted', '2031-05-14 11:00:00'),
            $this->fixtures->entry($this->fixtures->feed('epsilon'), 'Epsilon: muted', '2031-05-14 10:00:00'),
            $this->fixtures->entry($this->fixtures->feed('zeta'), 'Zeta', '2031-05-14 09:00:00'),
        ];
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 12:00:00', ...$members);
        $this->muteEntry($this->reader, $members[1], $this->rule);
        $this->muteEntry($this->reader, $members[2], $this->rule);

        self::assertSame(['Zeta', 'Delta: older'], $this->findHeadlines($story));
    }

    public function testCardHeadlinesLeaveAMutedPostsCardOut(): void
    {
        $shown = $this->shareCard('ann', 'Port strike halts traffic', 'https://outlet.example/strike');
        $muted = $this->shareCard('ben', 'Dockers walk out', 'https://other.example/strike');
        $story = $this->fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 12:00:00', [
            [$shown, 'outlet.example'],
            [$muted, 'other.example'],
        ]);
        $this->muteEntry($this->reader, $muted, $this->rule);

        self::assertSame(['Port strike halts traffic'], $this->findHeadlines($story));
    }

    public function testAFollowedStorysNewCountLeavesMutedMembersOut(): void
    {
        $this->followAStoryTheOtherMembersJoin();
        $this->muteEntry($this->reader, $this->members[2], $this->rule);

        self::assertSame([1], $this->followedNewCounts());
    }

    public function testAFollowedStorysNewCountKeepsAStarredMutedMember(): void
    {
        $this->followAStoryTheOtherMembersJoin();
        $this->muteEntry($this->reader, $this->members[2], $this->rule);
        $this->persistState($this->reader, $this->members[2], StateMarks::markFavorite(...));

        self::assertSame([2], $this->followedNewCounts());
    }

    private function followAStoryTheOtherMembersJoin(): void
    {
        $story = $this->fixtures->story(TrendingWindow::Day, '2031-05-14 09:00:00', $this->members[0]);
        $this->fixtures->follow($this->reader, $story, '2031-05-14 10:00:00');
        $this->fixtures->join($story, '2031-05-14 11:00:00', $this->members[1], $this->members[2]);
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

    private function persistStoryWithTheMembers(): TrendingStory
    {
        return $this->fixtures->story(TrendingWindow::Day, '2031-05-14 10:00:00', ...$this->members);
    }

    /** @return list<array{int, int}> each ranked story with its source count */
    private function ranked(): array
    {
        $this->fixtures->flush();
        $stories = $this->entityManager->getRepository(TrendingStory::class);
        self::assertInstanceOf(TrendingStoryRepository::class, $stories);

        return array_map(
            static fn (RankedStoryModel $story): array => [$story->storyId, $story->outletCount],
            $stories->rankedForUser(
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

    private function shareCard(string $account, string $cardTitle, string $cardUrl): Entry
    {
        return $this->fixtures->linkShare(
            $this->fixtures->feed($account, SocialNetwork::Mastodon),
            '2031-05-14 08:00:00',
            new LinkCardContent($cardUrl, $cardTitle, null, null, 'Outlet'),
        );
    }

    /** @return list<string> */
    private function findHeadlines(TrendingStory $story): array
    {
        $this->fixtures->flush();
        $stories = $this->entityManager->getRepository(TrendingStory::class);
        self::assertInstanceOf(TrendingStoryRepository::class, $stories);

        return array_map(
            static fn (StoryHeadlineModel $headline): string => $headline->headline,
            $stories->findMemberHeadlines($story->requireId(), 12),
        );
    }

    private function countSources(TrendingStory $story): StorySourcesModel
    {
        return $this->entries()->countSourcesAndShares(
            $this->queryFor($story),
            new \DateTimeImmutable(self::RISING_SINCE),
        );
    }

    private function queryFor(TrendingStory $story): TrendingStoryListQuery
    {
        $this->fixtures->flush();

        return new TrendingStoryListQuery($this->reader->requireId(), $story->requireId());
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

    private function label(User $owner, Entry $entry): void
    {
        $this->attachLabel($this->labelNamed($owner, 'label-' . $entry->requireId()), $entry);
    }

    private function share(Entry $entry): void
    {
        EntryShareFixtures::share($this->entityManager, $this->reader, $entry, new \DateTimeImmutable(self::AT));
        $this->entityManager->flush();
    }

    private function likeOnTheNetwork(Entry $entry): void
    {
        $item = LikedPostFixtures::linkNewItem(
            $this->entityManager,
            $entry,
            CanonicalItemKind::Mastodon,
            'item-' . $entry->requireId(),
        );
        LikedPostFixtures::persistLike($this->entityManager, $this->reader, $item, new \DateTimeImmutable(self::AT));
        $this->entityManager->flush();
    }

    private function vote(Entry $entry, VoteScore $score): void
    {
        $item = LikedPostFixtures::linkNewItem(
            $this->entityManager,
            $entry,
            CanonicalItemKind::Lemmy,
            'item-' . $entry->requireId(),
        );
        LikedPostFixtures::persistVote(
            $this->entityManager,
            $this->reader,
            $item,
            $score,
            new \DateTimeImmutable(self::AT),
        );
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
            $this->entries()->findUnreadMembersByStory($userId, $storyIds),
        );
    }
}
