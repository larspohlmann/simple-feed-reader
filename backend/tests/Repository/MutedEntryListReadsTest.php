<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Enum\MutedTermKind;
use App\Enum\VoteScore;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\EntryQuery;
use App\Repository\EntrySearchQuery;
use App\Service\Library\Search\Model\SearchTermsModel;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryShareFixtures;
use App\Tests\Support\LikedPostFixtures;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\StateMarks;
use PHPUnit\Framework\Attributes\DataProvider;

final class MutedEntryListReadsTest extends DbTestCase
{
    use MutesEntries;

    private const string AT = '2026-11-29 12:00:00';

    private User $user;

    private User $other;

    private Feed $feed;

    private Subscription $subscription;

    private MutedTerm $term;

    private Entry $muted;

    private Entry $starred;

    private Entry $plain;

    private Entry $labelled;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('muted-lists@example.com', new \DateTimeImmutable(self::AT));
        $this->other = new User('muted-lists-other@example.com', new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->other);
        $this->feed = $this->persistFeed('https://muted-lists.example/feed.xml');
        $this->subscription = $this->subscribe($this->user, $this->feed);
        $this->term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'election');

        $this->muted = $this->persistMutedEntry('Election A');
        $this->starred = $this->persistMutedEntry('Election B');
        $this->plain = $this->persistEntry($this->feed, 'Election C');
        $this->labelled = $this->persistMutedEntry('Election D');
        $this->persistState($this->starred, StateMarks::markFavorite(...));
        $this->label($this->user, $this->labelled);
    }

    public function testTheListHidesMutedEntriesButKeepsExemptOnes(): void
    {
        $tag = new Tag($this->user, 'news');
        $this->entityManager->persist($tag);
        $this->subscription->addTag($tag);
        $this->entityManager->flush();
        $expected = $this->collectEntryIds([$this->labelled, $this->plain, $this->starred]);
        $userId = $this->user->requireId();

        self::assertSame($expected, $this->listedIds(new EntryQuery($userId)));
        self::assertSame($expected, $this->listedIds(new EntryQuery($userId, view: EntryView::Unread)));
        self::assertSame($expected, $this->listedIds(new EntryQuery($userId, tagId: $tag->getId())));
        self::assertSame($expected, $this->listedIds(new EntryQuery($userId, feedGroup: FeedGroup::Tags)));
    }

    #[DataProvider('exemptions')]
    public function testEachExemptionKeepsAMutedEntry(string $exemption): void
    {
        $exempt = $this->persistMutedEntry('Election exempt');
        match ($exemption) {
            'starred' => $this->persistState($exempt, StateMarks::markFavorite(...)),
            'kept' => $this->persistState($exempt, StateMarks::markKept(...)),
            'local like' => $this->persistState(
                $exempt,
                static fn (EntryState $state): EntryState => StateMarks::markLiked(
                    $state,
                    new \DateTimeImmutable(self::AT),
                ),
            ),
            'network like' => $this->likeOnTheNetwork($exempt),
            'Lemmy up-vote' => $this->upvote($exempt),
            'shared' => $this->share($exempt),
            'labelled' => $this->label($this->user, $exempt),
            default => self::fail('No such exemption: ' . $exemption),
        };

        self::assertContains($exempt->requireId(), $this->listedIds(new EntryQuery($this->user->requireId())));
    }

    /** @return iterable<string, array{string}> */
    public static function exemptions(): iterable
    {
        foreach (['starred', 'kept', 'local like', 'network like', 'Lemmy up-vote', 'shared', 'labelled'] as $name) {
            yield $name => [$name];
        }
    }

    public function testAnotherUsersLabelDoesNotExempt(): void
    {
        $this->label($this->other, $this->muted);

        self::assertNotContains($this->muted->requireId(), $this->listedIds(new EntryQuery($this->user->requireId())));
    }

    public function testADownVoteDoesNotExempt(): void
    {
        $this->vote($this->muted, VoteScore::Down);

        self::assertNotContains($this->muted->requireId(), $this->listedIds(new EntryQuery($this->user->requireId())));
    }

    public function testTheFavoritesViewIsUntouched(): void
    {
        self::assertSame(
            $this->collectEntryIds([$this->starred]),
            $this->listedIds(new EntryQuery($this->user->requireId(), view: EntryView::Favorites)),
        );
    }

    public function testTheMutedOnlyListShowsExactlyWhatTheListHides(): void
    {
        self::assertSame(
            $this->collectEntryIds([$this->muted]),
            $this->listedIds((new EntryQuery($this->user->requireId()))->withMutedOnly()),
        );
    }

    public function testSearchHidesMutedEntries(): void
    {
        $rows = $this->repository()->searchForUser(
            new EntrySearchQuery($this->user->requireId(), SearchTermsModel::fromInput('election')),
        );

        self::assertSame(
            $this->collectEntryIds([$this->labelled, $this->plain, $this->starred]),
            self::collectIds($rows),
        );
    }

    public function testRowsByIdsHidesMutedEntries(): void
    {
        $rows = $this->repository()->rowsByIdsForUser(
            $this->user->requireId(),
            $this->collectEntryIds([$this->muted, $this->starred, $this->plain]),
        );

        self::assertSame($this->collectEntryIds([$this->plain, $this->starred]), self::collectIds($rows));
    }

    public function testCollapseKeepsTheUnmutedCopyOfAMutedArticle(): void
    {
        $shareFeed = $this->persistFeed('https://muted-lists-shares.example/feed.xml');
        $this->subscribe($this->user, $shareFeed);
        $mutedCopy = $this->persistCopy($this->feed, 'Election copy');
        $this->muteEntry($this->user, $mutedCopy, $this->term);
        $share = $this->persistCopy($shareFeed, 'A share');

        $listed = $this->listedIds(new EntryQuery($this->user->requireId()));

        self::assertContains($share->requireId(), $listed);
        self::assertNotContains($mutedCopy->requireId(), $listed);
    }

    public function testAnotherUsersMuteDoesNotHideMyEntry(): void
    {
        $this->subscribe($this->other, $this->feed);
        $othersTerm = $this->persistMutedTerm($this->other, MutedTermKind::Words, 'election');
        $this->muteEntry($this->other, $this->plain, $othersTerm);

        self::assertContains($this->plain->requireId(), $this->listedIds(new EntryQuery($this->user->requireId())));
    }

    public function testTheMutedCountIsWhatTheMutedListPagesThrough(): void
    {
        $query = new EntryQuery($this->user->requireId(), EntryView::Unread);

        self::assertSame(1, $this->repository()->countMutedForUser($query));
        self::assertCount(1, $this->repository()->listMutedForUser($query));
    }

    public function testAReaderWithNoMutedEntryCountsNoneFromOneProbe(): void
    {
        $this->subscribe($this->other, $this->feed);
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $mutedCount = $this->repository()->countMutedForUser(new EntryQuery($this->other->requireId()));

        self::assertSame(0, $mutedCount);
        self::assertCount(1, $recorder->queriesMatching('FROM muted_entry'));
        self::assertSame([], $recorder->queriesMatching('COUNT('));
    }

    private function repository(): EntryListRepository
    {
        $repository = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $repository);

        return $repository;
    }

    /** @return list<int> */
    private function listedIds(EntryQuery $query): array
    {
        return self::collectIds($this->repository()->listForUser($query));
    }

    /**
     * @param list<EntryListRow> $rows
     *
     * @return list<int>
     */
    private static function collectIds(array $rows): array
    {
        return array_map(static fn (EntryListRow $row): int => $row->entry->requireId(), $rows);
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

    private function subscribe(User $user, Feed $feed): Subscription
    {
        $subscription = new Subscription($user, $feed, new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        return $subscription;
    }

    private function persistMutedEntry(string $title): Entry
    {
        $entry = $this->persistEntry($this->feed, $title);
        $this->muteEntry($this->user, $entry, $this->term);

        return $entry;
    }

    private function persistCopy(Feed $feed, string $title): Entry
    {
        $at = new \DateTimeImmutable(self::AT);
        $entry = new Entry($feed, uniqid('copy-', true), 'https://news.example/x', $title, $at, $at, 'urlhash-x');
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    /** @param \Closure(EntryState): EntryState $mark */
    private function persistState(Entry $entry, \Closure $mark): void
    {
        $this->entityManager->persist($mark(new EntryState($this->user, $entry)));
        $this->entityManager->flush();
    }

    private function label(User $owner, Entry $entry): void
    {
        $label = new Label($owner, 'label-' . $entry->requireId());
        $this->entityManager->persist($label);
        $this->entityManager->persist(new EntryLabel($label, $entry));
        $this->entityManager->flush();
    }

    private function share(Entry $entry): void
    {
        EntryShareFixtures::share($this->entityManager, $this->user, $entry, new \DateTimeImmutable(self::AT));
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

    private function upvote(Entry $entry): void
    {
        $this->vote($entry, VoteScore::Up);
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
            $this->user,
            $item,
            $score,
            new \DateTimeImmutable(self::AT),
        );
        $this->entityManager->flush();
    }
}
