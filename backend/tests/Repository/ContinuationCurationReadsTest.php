<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\YourStreamEntry;
use App\Enum\CanonicalItemKind;
use App\Enum\InclusionSurface;
use App\Enum\RecommendationEngineKind;
use App\Repository\EntryListPage;
use App\Repository\EntryListRow;
use App\Repository\EntryRepository;
use App\Repository\ForYouFeedQuery;
use App\Repository\ReadingHistoryRepository;
use App\Repository\RecommendationCandidateRepository;
use App\Repository\RecommendationFeedRow;
use App\Repository\RecommendationItemRepository;
use App\Repository\TitledEntry;
use App\Repository\YourStreamEntryRepository;
use App\Repository\YourStreamSourceRepository;
use App\Service\Curation\YourStream\Model\RarityWindowModel;
use App\Service\Curation\YourStream\Model\StreamCandidateModel;
use App\Service\Curation\YourStream\Model\StreamEntryModel;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryShareFixtures;
use App\Tests\Support\LikedPostFixtures;
use App\Tests\Support\StateMarks;
use App\Tests\Support\StoresThreads;
use PHPUnit\Framework\Attributes\DataProvider;

final class ContinuationCurationReadsTest extends DbTestCase
{
    use StoresThreads;

    private const string AT = '2026-11-29 12:00:00';

    private User $user;

    private Feed $feed;

    private Entry $root;

    private Entry $continuation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('continuation-curation@example.com', new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->user);
        $this->feed = $this->persistFeed('https://continuation-curation.example/feed.xml');
        $this->entityManager->persist(new Subscription($this->user, $this->feed, new \DateTimeImmutable(self::AT)));
        [$this->root, [$this->continuation]] = $this->persistThread($this->feed, 1);
    }

    public function testThePoolLeavesTheContinuationOutAndTakesAReplyToAnotherAuthor(): void
    {
        $reply = $this->persistEntry($this->feed, 'A reply to Bob');
        $reply->setDiscussion($reply->getDiscussion()->withReplyParent('https://mastodon.example/@bob/100'));
        $this->entityManager->flush();

        $pool = $this->candidates()->newestPool(
            $this->user->requireId(),
            new \DateTimeImmutable('2026-01-01 00:00:00'),
            50,
        );

        self::assertSame($this->sortedIds([$this->root, $reply]), $this->sortedTitledIds($pool));
    }

    public function testAResumedRunDropsTheContinuationAndItsSpanCountsTheRootOnly(): void
    {
        $userId = $this->user->requireId();
        $thread = [$this->root->requireId(), $this->continuation->requireId()];
        $resumed = $this->candidates()->forIds($userId, $thread);

        self::assertSame([$this->root->requireId()], $this->sortedTitledIds($resumed));
        self::assertSame(1, (int) $this->candidates()->span($userId, $thread)['total']);
    }

    public function testForYouListsAndCountsTheRootOnly(): void
    {
        $this->recommend([$this->root, $this->continuation]);
        $userId = $this->user->requireId();

        $listed = array_map(
            static fn (RecommendationFeedRow $row): int => $row->row->entry->requireId(),
            $this->items()->listForYou(new ForYouFeedQuery($this->user, null, 50), null),
        );

        self::assertSame([$this->root->requireId()], $listed);
        self::assertSame(1, $this->items()->countForYou($userId));
        self::assertSame(1, $this->items()->countForYouIncludingRead($userId));
    }

    /** @param \Closure(self, Entry): void $mark */
    #[DataProvider('historySections')]
    public function testAHistorySectionListsTheRootOnly(string $section, \Closure $mark): void
    {
        $mark($this, $this->root);
        $mark($this, $this->continuation);
        $history = new ReadingHistoryRepository($this->entityManager);
        $userId = $this->user->requireId();

        $listed = match ($section) {
            'favorites' => $history->favorites($userId, 10),
            'kept' => $history->kept($userId, 10),
            'locally liked', 'liked on the network' => $history->liked($userId, 10),
            'shared' => $history->shared($userId, 10),
            default => self::fail('No such section: ' . $section),
        };

        self::assertSame([$this->root->requireId()], $this->sortedTitledIds($listed));
        self::assertSame(
            [$this->root->requireId()],
            $history->findInterestEntryIds($userId, 10, InclusionSurface::ForYou),
        );
    }

    /** @return iterable<string, array{string, \Closure(self, Entry): void}> */
    public static function historySections(): iterable
    {
        yield 'favorites' => ['favorites', static fn (self $test, Entry $entry) => $test->markState(
            $entry,
            StateMarks::markFavorite(...),
        )];
        yield 'kept' => ['kept', static fn (self $test, Entry $entry) => $test->markState(
            $entry,
            StateMarks::markKept(...),
        )];
        yield 'locally liked' => ['locally liked', static fn (self $test, Entry $entry) => $test->markState(
            $entry,
            static fn (EntryState $state): EntryState => StateMarks::markLiked(
                $state,
                new \DateTimeImmutable(self::AT),
            ),
        )];
        yield 'liked on the network' => [
            'liked on the network',
            static fn (self $test, Entry $entry) => $test->likeOnTheNetwork($entry),
        ];
        yield 'shared' => ['shared', static fn (self $test, Entry $entry) => $test->share($entry)];
    }

    public function testViewedHistoryListsTheRootOnly(): void
    {
        foreach ([$this->root, $this->continuation] as $entry) {
            $state = new EntryState($this->user, $entry);
            $state->markViewed(new \DateTimeImmutable(self::AT));
            $this->entityManager->persist($state);
        }
        $this->entityManager->flush();

        $viewed = (new ReadingHistoryRepository($this->entityManager))->viewed($this->user->requireId(), 10);

        self::assertSame([$this->root->requireId()], $this->sortedTitledIds($viewed));
    }

    public function testYourStreamTakesNoContinuationAsACandidate(): void
    {
        $sources = $this->streamSources();
        $userId = $this->user->requireId();
        $thread = [$this->root->requireId(), $this->continuation->requireId()];

        $candidates = $sources->findCandidates([$userId], $thread, new \DateTimeImmutable('2026-01-01 00:00:00'));
        $newest = $sources->findNewestEntries(
            $userId,
            new RarityWindowModel(new \DateTimeImmutable('2026-01-01 00:00:00'), 0),
            PHP_INT_MAX,
            10,
        );

        self::assertSame(
            [$this->root->requireId()],
            array_map(static fn (StreamCandidateModel $candidate): int => $candidate->entry->id, $candidates),
        );
        self::assertSame(
            [$this->root->requireId()],
            array_map(static fn (StreamEntryModel $entry): int => $entry->id, $newest),
        );
        self::assertSame(
            [$this->root->requireId()],
            array_map(static fn (StreamEntryModel $entry): int => $entry->id, $sources->findEntries($thread)),
        );
    }

    public function testYourStreamListsAndTalliesTheRootOnlyWhenTheContinuationKeptAMembership(): void
    {
        foreach ([$this->root, $this->continuation] as $entry) {
            $this->entityManager->persist(
                new YourStreamEntry($this->user, $entry, new \DateTimeImmutable(self::AT), 1.0, 'thread'),
            );
        }
        $this->entityManager->flush();
        $userId = $this->user->requireId();
        $members = $this->streamEntries();

        $listed = EntryListRow::collectEntryIds($members->listMembers($userId, new EntryListPage()));
        $unread = $members->findUnreadMemberIdsUpTo($userId, new \DateTimeImmutable('2026-12-31 00:00:00'));

        self::assertSame([$this->root->requireId()], $listed);
        self::assertSame([$this->root->requireId()], $unread);
        self::assertSame(1, $members->countMembersAndUnread($userId)->entryCount);
    }

    public function testTheBackupWalksTheRootOnly(): void
    {
        $entries = $this->entityManager->getRepository(Entry::class);
        self::assertInstanceOf(EntryRepository::class, $entries);

        $walked = $entries->findForFeedAfterId($this->feed->requireId(), 0, 10);

        self::assertSame([$this->root->requireId()], $this->sortedIds($walked));
    }

    /** @param \Closure(EntryState): EntryState $mark */
    private function markState(Entry $entry, \Closure $mark): void
    {
        $this->entityManager->persist($mark(new EntryState($this->user, $entry)));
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
        LikedPostFixtures::persistLike($this->entityManager, $this->user, $item, new \DateTimeImmutable(self::AT));
        $this->entityManager->flush();
    }

    private function share(Entry $entry): void
    {
        EntryShareFixtures::share($this->entityManager, $this->user, $entry, new \DateTimeImmutable(self::AT));
        $this->entityManager->flush();
    }

    /** @param list<Entry> $entries */
    private function recommend(array $entries): void
    {
        $run = new RecommendationRun($this->user, new \DateTimeImmutable('2026-11-29 09:00:00'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-11-29 09:05:00'));
        $this->entityManager->persist($run);
        foreach ($entries as $position => $entry) {
            $this->entityManager->persist(new RecommendationItem($run, $entry, $position + 1, 'reason'));
        }
        $this->entityManager->flush();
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
     * @param list<TitledEntry> $titledEntries
     *
     * @return list<int>
     */
    private function sortedTitledIds(array $titledEntries): array
    {
        return $this->sortedIds(array_map(static fn (TitledEntry $titled): Entry => $titled->entry, $titledEntries));
    }

    private function candidates(): RecommendationCandidateRepository
    {
        $repository = self::getContainer()->get(RecommendationCandidateRepository::class);
        self::assertInstanceOf(RecommendationCandidateRepository::class, $repository);

        return $repository;
    }

    private function items(): RecommendationItemRepository
    {
        $repository = $this->entityManager->getRepository(RecommendationItem::class);
        self::assertInstanceOf(RecommendationItemRepository::class, $repository);

        return $repository;
    }

    private function streamSources(): YourStreamSourceRepository
    {
        $repository = self::getContainer()->get(YourStreamSourceRepository::class);
        self::assertInstanceOf(YourStreamSourceRepository::class, $repository);

        return $repository;
    }

    private function streamEntries(): YourStreamEntryRepository
    {
        $repository = self::getContainer()->get(YourStreamEntryRepository::class);
        self::assertInstanceOf(YourStreamEntryRepository::class, $repository);

        return $repository;
    }
}
