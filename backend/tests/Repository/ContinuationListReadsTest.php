<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Enum\RuleConditionKind;
use App\Repository\DatabaseSavedSearchMatcher;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\EntryMembershipSweepRepository;
use App\Repository\EntryQuery;
use App\Repository\EntrySearchQuery;
use App\Repository\Exception\RecordNotFoundException;
use App\Repository\SavedSearchEntryRepository;
use App\Repository\SavedSearchListQuery;
use App\Service\Library\Search\Model\SavedSearchTermModel;
use App\Service\Library\Search\Model\SearchTermsModel;
use App\Tests\DbTestCase;
use App\Tests\Support\StateMarks;
use App\Tests\Support\StoresThreads;
use PHPUnit\Framework\Attributes\DataProvider;

final class ContinuationListReadsTest extends DbTestCase
{
    use StoresThreads;

    private const string AT = '2026-11-29 12:00:00';

    private User $user;

    private Feed $feed;

    private Subscription $subscription;

    private Entry $root;

    /** @var list<Entry> */
    private array $continuations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('continuation-lists@example.com', new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->user);
        $this->feed = $this->persistFeed('https://continuation-lists.example/feed.xml');
        $this->subscription = $this->subscribe($this->feed);
        [$this->root, $this->continuations] = $this->persistThread($this->feed, 2);
    }

    public function testTheListScopesListTheRootOnly(): void
    {
        $tag = new Tag($this->user, 'threads');
        $this->entityManager->persist($tag);
        $this->subscription->addTag($tag);
        $this->entityManager->flush();
        $userId = $this->user->requireId();
        $expected = [$this->root->requireId()];

        self::assertSame($expected, $this->listedIds(new EntryQuery($userId)));
        self::assertSame($expected, $this->listedIds(new EntryQuery($userId, view: EntryView::Unread)));
        $subscriptionId = $this->subscription->getId();
        self::assertSame($expected, $this->listedIds(new EntryQuery($userId, subscriptionId: $subscriptionId)));
        self::assertSame($expected, $this->listedIds(new EntryQuery($userId, tagId: $tag->getId())));
        self::assertSame($expected, $this->listedIds(new EntryQuery($userId, feedGroup: FeedGroup::Tags)));
    }

    /** @param \Closure(EntryState): EntryState $mark */
    #[DataProvider('markedViews')]
    public function testAMarkedViewListsTheRootOnly(EntryView $view, \Closure $mark): void
    {
        foreach ($this->collectThread() as $entry) {
            $this->entityManager->persist($mark(new EntryState($this->user, $entry)));
        }
        $this->entityManager->flush();

        self::assertSame(
            [$this->root->requireId()],
            $this->listedIds(new EntryQuery($this->user->requireId(), view: $view)),
        );
    }

    /** @return iterable<string, array{EntryView, \Closure(EntryState): EntryState}> */
    public static function markedViews(): iterable
    {
        yield 'favorites' => [EntryView::Favorites, StateMarks::markFavorite(...)];
        yield 'kept' => [EntryView::Kept, StateMarks::markKept(...)];
        yield 'liked' => [
            EntryView::Liked,
            static fn (EntryState $state): EntryState => StateMarks::markLiked(
                $state,
                new \DateTimeImmutable(self::AT),
            ),
        ];
    }

    public function testTheMutedListListsTheRootOnly(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'thread');
        foreach ($this->collectThread() as $entry) {
            $this->muteEntry($this->user, $entry, $rule);
        }

        $rows = $this->repository()->listMutedForUser(new EntryQuery($this->user->requireId()));

        self::assertSame([$this->root->requireId()], EntryListRow::collectEntryIds($rows));
    }

    public function testSearchFindsNothingOnlyAContinuationHolds(): void
    {
        $rows = $this->repository()->searchForUser($this->search('continuation'));

        self::assertSame([], $rows);
        self::assertSame(
            [$this->root->requireId()],
            EntryListRow::collectEntryIds($this->repository()->searchForUser($this->search('root'))),
        );
    }

    public function testSearchScopedMarkReadFlipsNoContinuation(): void
    {
        $ids = $this->repository()->unreadMatchingEntryIdsForUser(
            $this->search('thread'),
            new \DateTimeImmutable('2026-12-31 00:00:00'),
        );

        self::assertSame([$this->root->requireId()], $ids);
    }

    public function testRowsByIdsAndCompletionRowsKeepTheRootOnly(): void
    {
        $userId = $this->user->requireId();
        $ids = $this->collectEntryIds($this->collectThread());

        self::assertSame(
            [$this->root->requireId()],
            EntryListRow::collectEntryIds($this->repository()->rowsByIdsForUser($userId, $ids)),
        );
        self::assertSame(
            [$this->root->requireId()],
            EntryListRow::collectEntryIds($this->repository()->findCompletionRowsForUser($userId, $ids)),
        );
    }

    public function testAnOlderContinuationDoesNotCollapseAListedCopy(): void
    {
        $shareFeed = $this->persistFeed('https://continuation-lists-shares.example/feed.xml');
        $this->subscribe($shareFeed);
        $continuation = $this->persistCopy($this->feed, 'Thread continuation copy');
        $continuation->setParent($this->root);
        $this->entityManager->flush();
        $copy = $this->persistCopy($shareFeed, 'A share');

        $rows = $this->repository()->listForUser(new EntryQuery($this->user->requireId()));

        self::assertSame(
            $this->collectEntryIds([$copy, $this->root]),
            EntryListRow::collectEntryIds($rows),
        );
    }

    public function testTheDuplicateAttacherOffersNoContinuationAsACopy(): void
    {
        $shareFeed = $this->persistFeed('https://continuation-lists-shares.example/feed.xml');
        $this->subscribe($shareFeed);
        $copy = $this->persistCopy($shareFeed, 'A share');
        $continuation = $this->persistCopy($this->feed, 'Thread continuation copy');
        $continuation->setParent($this->root);
        $this->entityManager->flush();

        $rows = $this->repository()->listForUser(new EntryQuery($this->user->requireId()));

        $copyRows = array_values(array_filter(
            $rows,
            static fn (EntryListRow $row): bool => $row->entry->requireId() === $copy->requireId(),
        ));
        self::assertCount(1, $copyRows);
        self::assertSame([], $copyRows[0]->duplicates);
    }

    public function testAContinuationHasNoDetailRow(): void
    {
        $this->expectException(RecordNotFoundException::class);

        $this->repository()->getRowForUser($this->user->requireId(), $this->continuations[0]->requireId());
    }

    public function testAContinuationTakesNoAction(): void
    {
        $this->expectException(RecordNotFoundException::class);

        $this->repository()->getOneSubscribedForUser($this->user->requireId(), $this->continuations[1]->requireId());
    }

    public function testTheRootStillTakesActions(): void
    {
        $entry = $this->repository()->getOneSubscribedForUser($this->user->requireId(), $this->root->requireId());

        self::assertSame($this->root->requireId(), $entry->requireId());
    }

    public function testASavedSearchMatchesNoContinuation(): void
    {
        $matcher = self::getContainer()->get(DatabaseSavedSearchMatcher::class);
        self::assertInstanceOf(DatabaseSavedSearchMatcher::class, $matcher);

        $matches = $matcher->matchingIds(
            [new SavedSearchTermModel(1, SearchTermsModel::fromInput('thread'))],
            $this->collectEntryIds($this->collectThread()),
        );

        self::assertSame([1 => [$this->root->requireId()]], $matches);
    }

    public function testTheMembershipSweepWalksRootsOnly(): void
    {
        $sweep = self::getContainer()->get(EntryMembershipSweepRepository::class);
        self::assertInstanceOf(EntryMembershipSweepRepository::class, $sweep);

        $ids = $sweep->idsBetween($this->root->requireId() - 1, $this->continuations[1]->requireId(), 10);

        self::assertSame([$this->root->requireId()], $ids);
    }

    public function testASavedSearchListsItsRootMembersOnly(): void
    {
        $search = new SavedSearch($this->user, 'thread', false);
        $this->entityManager->persist($search);
        foreach ($this->collectThread() as $entry) {
            $this->entityManager->persist(new SavedSearchEntry($search, $entry, new \DateTimeImmutable(self::AT)));
        }
        $this->entityManager->flush();
        $members = self::getContainer()->get(SavedSearchEntryRepository::class);
        self::assertInstanceOf(SavedSearchEntryRepository::class, $members);

        $rows = $members->listMembers(new SavedSearchListQuery($this->user->requireId(), [$search->requireId()]));

        self::assertSame([$this->root->requireId()], EntryListRow::collectEntryIds($rows));
    }

    private function repository(): EntryListRepository
    {
        $repository = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $repository);

        return $repository;
    }

    private function search(string $input): EntrySearchQuery
    {
        return new EntrySearchQuery($this->user->requireId(), SearchTermsModel::fromInput($input));
    }

    /** @return list<int> */
    private function listedIds(EntryQuery $query): array
    {
        return EntryListRow::collectEntryIds($this->repository()->listForUser($query));
    }

    /** @return list<Entry> */
    private function collectThread(): array
    {
        return [$this->root, ...$this->continuations];
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int>
     */
    private function collectEntryIds(array $entries): array
    {
        return array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
    }

    private function subscribe(Feed $feed): Subscription
    {
        $subscription = new Subscription($this->user, $feed, new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        return $subscription;
    }

    private function persistCopy(Feed $feed, string $title): Entry
    {
        $at = new \DateTimeImmutable('2026-11-29 11:00:00');
        $entry = new Entry($feed, uniqid('copy-', true), 'https://news.example/x', $title, $at, $at, 'urlhash-x');
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }
}
