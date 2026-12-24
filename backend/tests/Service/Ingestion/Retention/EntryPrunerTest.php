<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Retention;

use App\Entity\ArticleSummary;
use App\Entity\CanonicalItem;
use App\Entity\DiscussionVote;
use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Entity\PostCommunity;
use App\Entity\QuotedPostContent;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Entity\RetentionWindows;
use App\Entity\SharedLink;
use App\Entity\SocialLike;
use App\Entity\SummaryTarget;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\RecommendationEngineKind;
use App\Enum\SourceFormat;
use App\Enum\VoteScore;
use App\Repository\RetentionRepository;
use App\Service\Ingestion\Retention\EntryPruner;
use App\Service\Ingestion\Retention\RetentionSettings;
use App\Service\Library\Search\EntryIndexer;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\EntryIndexers;
use App\Tests\Support\LemmyPostEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\OpenedPages;
use App\Tests\Support\PostEnrichers;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\StateMarks;
use App\Tests\Support\ThreadChains;
use Symfony\Component\Clock\MockClock;

final class EntryPrunerTest extends DbTestCase
{
    use NamesLabels;
    use SeedsUsers;

    /** EntryPruner's private floor: a feed filled to it puts any older entry seeded afterwards past it. */
    private const int FLOOR = 20;

    /** Above the floor, so the pruner's clamp cannot mask the cap boundary a test exercises. */
    private const int CAP_ABOVE_THE_FLOOR = self::FLOOR + 2;

    private EntryPruner $pruner;
    private MockClock $clock;
    private RecordingSearchIndexWriter $indexWriter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-07-21 12:00:00', 'UTC');
        $this->indexWriter = new RecordingSearchIndexWriter();
        $this->pruner = new EntryPruner(
            $this->retention(),
            $this->settings(),
            $this->clock,
            $this->indexer(),
            PostEnrichers::sharedLinks($this->entityManager),
            OpenedPages::repository($this->entityManager),
            CanonicalItems::readRepository($this->entityManager),
        );
    }

    private function indexer(): EntryIndexer
    {
        return EntryIndexers::with($this->indexWriter);
    }

    private function prunerWithCap(int $cap): EntryPruner
    {
        return new EntryPruner(
            $this->retention(),
            $this->settings(),
            $this->clock,
            $this->indexer(),
            PostEnrichers::sharedLinks($this->entityManager),
            OpenedPages::repository($this->entityManager),
            CanonicalItems::readRepository($this->entityManager),
            $cap,
        );
    }

    private function settings(): RetentionSettings
    {
        return self::getContainer()->get(RetentionSettings::class);
    }

    private function retention(): RetentionRepository
    {
        return new RetentionRepository(
            $this->entityManager,
            ThreadChains::repository($this->entityManager),
        );
    }

    private function daysAgo(int $days): \DateTimeImmutable
    {
        return $this->clock->now()->modify(sprintf('-%d days', $days));
    }

    /**
     * A feed with `$count` entries, all fetched at `$createdAt` (defaults to
     * now). Entries rank newest-first by insertion order for callers that
     * care about which ones a floor or a cap would drop.
     */
    private function feedWithEntries(int $count, ?\DateTimeImmutable $createdAt = null): Feed
    {
        return $this->withEntries(new Feed('https://example.com/feed-' . uniqid('', true)), $count, $createdAt);
    }

    /** A Mastodon profile feed: FeedNetworkListener classifies it by its URL on flush. */
    private function socialFeedWithEntries(int $count, \DateTimeImmutable $createdAt): Feed
    {
        $handle = 'user' . uniqid('', true);
        $feed = $this->withEntries(new Feed('https://mastodon.social/@' . $handle . '.rss'), $count, $createdAt);
        self::assertNotNull($feed->getNetwork());

        return $feed;
    }

    private function withEntries(Feed $feed, int $count, ?\DateTimeImmutable $createdAt): Feed
    {
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        $fetchedAt = $createdAt ?? $this->clock->now();
        for ($index = 0; $index < $count; ++$index) {
            $this->persistEntry($feed, sprintf('entry-%d', $index), $fetchedAt);
        }
        $this->entityManager->flush();

        return $feed;
    }

    /**
     * One extra entry on an existing feed, fetched at `$createdAt` and sorted
     * at `$effectiveDate` (defaults to `$createdAt`).
     */
    private function seedEntry(
        Feed $feed,
        string $guid,
        \DateTimeImmutable $createdAt,
        ?\DateTimeImmutable $effectiveDate = null,
    ): Entry {
        $entry = $this->persistEntry($feed, $guid, $createdAt, $effectiveDate);
        $this->entityManager->flush();

        return $entry;
    }

    private function persistEntry(
        Feed $feed,
        string $guid,
        \DateTimeImmutable $createdAt,
        ?\DateTimeImmutable $effectiveDate = null,
    ): Entry {
        $entry = new Entry($feed, $guid, null, 'Title ' . $guid, $createdAt, $effectiveDate ?? $createdAt);
        $entry->setPublishedAt($createdAt);
        $this->entityManager->persist($entry);

        return $entry;
    }

    private function labelEntry(Entry $entry, string $name): EntryLabel
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'labeller@example.com']);
        if (null === $user) {
            $user = new User('labeller@example.com', $this->clock->now());
            $this->entityManager->persist($user);
            $this->entityManager->flush();
        }

        return $this->attachLabel($this->labelNamed($user, $name), $entry);
    }

    private function findByGuid(Feed $feed, string $guid): ?Entry
    {
        return $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed, 'guid.value' => $guid]);
    }

    /** @return list<Entry> */
    private function findAllEntries(Feed $feed): array
    {
        return $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]);
    }

    /** @return list<string> */
    private function remainingGuids(Feed $feed): array
    {
        return array_map(
            static fn (Entry $entry): string => $entry->getGuid(),
            $this->findAllEntries($feed),
        );
    }

    /** @return list<string> */
    private static function entryGuids(int $first, int $last): array
    {
        return array_map(static fn (int $index): string => "entry-{$index}", range($first, $last));
    }

    public function testKeepsAnOldArticleThatWasFetchedRecently(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(1));
        $this->seedEntry($feed, 'archive', $this->daysAgo(2), $this->daysAgo(2000));

        $this->pruner->prune();

        self::assertNotNull($this->findByGuid($feed, 'archive'));
    }

    /** One burst shares a `createdAt`, so the floor breaks the tie by id: the lowest ids, fetched first, go. */
    public function testDeletesAnArticleFetchedBeforeTheRetentionWindow(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR + 10, $this->daysAgo(100));

        self::assertSame(10, $this->pruner->prune());
        self::assertEqualsCanonicalizing(self::entryGuids(10, self::FLOOR + 9), $this->remainingGuids($feed));
    }

    /** Only the cutoff separates the stale entry from the recent one past the floor. */
    public function testAgePassDeletesOnlyTheEntryPastTheCutoff(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR + 1, $this->daysAgo(1));
        $this->seedEntry($feed, 'stale', $this->daysAgo(100));

        self::assertSame(1, $this->pruner->prune());
        self::assertNull($this->findByGuid($feed, 'stale'));
        self::assertCount(self::FLOOR + 1, $this->findAllEntries($feed));
    }

    public function testDeletesASocialPostFetchedBeforeTheSocialWindow(): void
    {
        $feed = $this->socialFeedWithEntries(self::FLOOR, $this->daysAgo(1));
        $this->seedEntry($feed, 'stale', $this->daysAgo(8));
        $this->seedEntry($feed, 'recent', $this->daysAgo(6));

        self::assertSame(1, $this->pruner->prune());
        self::assertNull($this->findByGuid($feed, 'stale'));
        self::assertNotNull($this->findByGuid($feed, 'recent'));
    }

    public function testTheStoredWindowsSetBothCutoffs(): void
    {
        $this->settings()->update(new RetentionWindows(entryDays: 30, socialDays: 2));
        $rss = $this->feedWithEntries(self::FLOOR, $this->daysAgo(1));
        $this->seedEntry($rss, 'stale', $this->daysAgo(31));
        $this->seedEntry($rss, 'recent', $this->daysAgo(29));
        $social = $this->socialFeedWithEntries(self::FLOOR, $this->daysAgo(1));
        $this->seedEntry($social, 'stale', $this->daysAgo(3));

        self::assertSame(2, $this->pruner->prune());
        self::assertNull($this->findByGuid($rss, 'stale'));
        self::assertNotNull($this->findByGuid($rss, 'recent'));
        self::assertNull($this->findByGuid($social, 'stale'));
    }

    public function testASocialWindowLongerThanTheEntryWindowStillHolds(): void
    {
        $this->settings()->update(new RetentionWindows(entryDays: 14, socialDays: 30));
        $social = $this->socialFeedWithEntries(self::FLOOR, $this->daysAgo(1));
        $this->seedEntry($social, 'three-weeks-old', $this->daysAgo(21));

        self::assertSame(0, $this->pruner->prune());
        self::assertNotNull($this->findByGuid($social, 'three-weeks-old'));
    }

    public function testKeepsAnRssEntryPastTheSocialWindow(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(1));
        $this->seedEntry($feed, 'week-old', $this->daysAgo(8));

        self::assertSame(0, $this->pruner->prune());
        self::assertNotNull($this->findByGuid($feed, 'week-old'));
    }

    public function testASocialFeedKeepsItsFloorAndProtectedPosts(): void
    {
        $feed = $this->socialFeedWithEntries(self::FLOOR + 1, $this->daysAgo(30));
        $favorite = $this->seedEntry($feed, 'favorite', $this->daysAgo(31));
        $user = new User('reader@example.com', $this->clock->now());
        $this->entityManager->persist($user);
        $state = new EntryState($user, $favorite);
        StateMarks::markFavorite($state);
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        self::assertSame(1, $this->pruner->prune());
        self::assertNotNull($this->findByGuid($feed, 'favorite'));
        self::assertCount(self::FLOOR + 1, $this->findAllEntries($feed));
    }

    /** A bulk DELETE fires no ORM event, so the pruner forgets the ids itself: exactly the ids the DELETE removed. */
    public function testPruningTellsTheIndexToForgetExactlyTheDeletedIds(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR + 10, $this->daysAgo(100));
        $idsByGuid = [];
        foreach ($this->findAllEntries($feed) as $entry) {
            $idsByGuid[$entry->getGuid()] = $entry->getId();
        }
        $expectedForgottenIds = array_map(
            static fn (int $index): int => (int) $idsByGuid["entry-{$index}"],
            range(0, 9),
        );

        $this->pruner->prune();

        self::assertEqualsCanonicalizing($expectedForgottenIds, array_merge(...$this->indexWriter->forgets));
    }

    public function testAPrunedThreadRootTakesItsChainAndTheIndexForgetsIt(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(1));
        $root = $this->seedEntry($feed, 'root', $this->daysAgo(100));
        $continuation = $this->seedEntry($feed, 'continuation', $this->daysAgo(100));
        $continuation->setParent($root);
        $this->entityManager->flush();
        $expectedForgottenIds = [$continuation->requireId(), $root->requireId()];

        self::assertSame(2, $this->pruner->prune());

        self::assertSame($expectedForgottenIds, array_merge(...$this->indexWriter->forgets));
        self::assertEqualsCanonicalizing(self::entryGuids(0, self::FLOOR - 1), $this->remainingGuids($feed));
    }

    /**
     * An unreachable search engine must never fail a prune: EntryIndexer swallows the outage, and this pins the wiring.
     */
    public function testPruningSucceedsEvenWhenTheIndexIsUnreachable(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR + 10, $this->daysAgo(100));
        $failingWriter = new RecordingSearchIndexWriter(new SearchEngineUnavailableException('down'));
        $pruner = new EntryPruner(
            $this->retention(),
            $this->settings(),
            $this->clock,
            EntryIndexers::with($failingWriter),
            PostEnrichers::sharedLinks($this->entityManager),
            OpenedPages::repository($this->entityManager),
            CanonicalItems::readRepository($this->entityManager),
        );

        self::assertSame(10, $pruner->prune());
        self::assertEqualsCanonicalizing(self::entryGuids(10, self::FLOOR + 9), $this->remainingGuids($feed));
    }

    public function testNeverDeletesAFeedsNewestEntriesWithinTheFloor(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR + 5, $this->daysAgo(100));

        $this->pruner->prune();

        self::assertEqualsCanonicalizing(self::entryGuids(5, self::FLOOR + 4), $this->remainingGuids($feed));
    }

    public function testAFeedOfOldEntriesAtTheFloorLosesNone(): void
    {
        $this->feedWithEntries(self::FLOOR, $this->daysAgo(100));

        self::assertSame(0, $this->pruner->prune());
    }

    /** Two feeds one old entry past the floor each lose entry-0; the total sums both feeds, not the last one. */
    public function testAgePassSumsDeletionsAcrossFeeds(): void
    {
        $feedA = $this->feedWithEntries(self::FLOOR + 1, $this->daysAgo(100));
        $feedB = $this->feedWithEntries(self::FLOOR + 1, $this->daysAgo(100));

        self::assertSame(2, $this->pruner->prune());
        self::assertEqualsCanonicalizing(self::entryGuids(1, self::FLOOR), $this->remainingGuids($feedA));
        self::assertEqualsCanonicalizing(self::entryGuids(1, self::FLOOR), $this->remainingGuids($feedB));
    }

    /**
     * Two separate feeds, each one entry past the cap: the total must be the
     * sum across feeds, not just the last feed scanned.
     */
    public function testCapPassSumsDeletionsAcrossFeeds(): void
    {
        $cap = self::CAP_ABOVE_THE_FLOOR;
        $pruner = $this->prunerWithCap($cap);

        $this->feedWithEntries($cap + 1, $this->daysAgo(1));
        $this->feedWithEntries($cap + 1, $this->daysAgo(1));

        self::assertSame(2, $pruner->prune());
    }

    /**
     * `$cap + 2` entries sharing one `createdAt` (a burst fetch): the cap
     * keeps the highest ids and drops the two lowest, tie-broken by id
     * alone.
     */
    public function testCapPassBreaksATieById(): void
    {
        $cap = self::CAP_ABOVE_THE_FLOOR;
        $pruner = $this->prunerWithCap($cap);

        $feed = $this->feedWithEntries($cap + 2, $this->daysAgo(1));

        self::assertSame(2, $pruner->prune());
        self::assertEqualsCanonicalizing(self::entryGuids(2, $cap + 1), $this->remainingGuids($feed));
    }

    public function testPrunesOldEntriesButKeepsProtectedAndRecent(): void
    {
        $user = new User('reader@example.com', $this->clock->now());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));

        $old = $this->daysAgo(120);
        $this->seedEntry($feed, 'old-plain', $old);
        $favorite = $this->seedEntry($feed, 'old-favorite', $old);
        $kept = $this->seedEntry($feed, 'old-kept', $old);
        $oldButRead = $this->seedEntry($feed, 'old-read', $old);

        $favoriteState = new EntryState($user, $favorite);
        StateMarks::markFavorite($favoriteState);
        $keptState = new EntryState($user, $kept);
        StateMarks::markKept($keptState);
        $readState = new EntryState($user, $oldButRead);
        $readState->hide(new \DateTimeImmutable('2026-07-01 09:00:00'));
        $this->entityManager->persist($favoriteState);
        $this->entityManager->persist($keptState);
        $this->entityManager->persist($readState);
        $this->entityManager->flush();

        $pruned = $this->pruner->prune();

        self::assertSame(2, $pruned);
        $remainingGuids = array_map(
            static fn (Entry $entry): string => $entry->getGuid(),
            array_filter($this->findAllEntries($feed), static fn (Entry $entry): bool => !str_starts_with(
                $entry->getGuid(),
                'entry-',
            )),
        );
        sort($remainingGuids);
        self::assertSame(['old-favorite', 'old-kept'], $remainingGuids);
    }

    public function testASharedEntryIsProtectedFromPruning(): void
    {
        $user = new User('sharer@example.com', $this->clock->now());
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));
        $old = $this->daysAgo(120);
        $this->seedEntry($feed, 'old-plain', $old);
        $shared = $this->seedEntry($feed, 'old-shared', $old);
        $this->entityManager->persist(new EntryShare($user, $shared, new \DateTimeImmutable('2026-10-02T10:00:00Z')));
        $this->entityManager->flush();

        $pruned = $this->pruner->prune();

        self::assertSame(1, $pruned);
        $guids = array_map(static fn (Entry $entry): string => $entry->getGuid(), $this->findAllEntries($feed));
        self::assertContains('old-shared', $guids);
        self::assertNotContains('old-plain', $guids);
    }

    public function testALabelledArticleOutlivesTheAgeLimit(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));
        $this->seedEntry($feed, 'old-plain', $this->daysAgo(120));
        $this->labelEntry($this->seedEntry($feed, 'old-labelled', $this->daysAgo(120)), 'Work');

        self::assertSame(1, $this->pruner->prune());

        self::assertNotNull($this->findByGuid($feed, 'old-labelled'));
        self::assertNull($this->findByGuid($feed, 'old-plain'));
    }

    public function testCleanUpDeletesAPostWithOnlyARuleLabel(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));
        $byRule = $this->seedEntry($feed, 'old-labelled-by-rule', $this->daysAgo(120));
        $byBoth = $this->seedEntry($feed, 'old-labelled-by-both', $this->daysAgo(120));
        $user = $this->labelEntry($byBoth, 'Work')->getLabel()->getUser();
        $rule = $this->persistLabelingRule($user);
        $this->attachLabelByRule($this->labelNamed($user, 'Later'), $byRule, $rule);
        $this->attachLabelByRule($this->labelNamed($user, 'Later'), $byBoth, $rule);

        self::assertSame(1, $this->pruner->prune());

        self::assertNull($this->findByGuid($feed, 'old-labelled-by-rule'));
        self::assertNotNull($this->findByGuid($feed, 'old-labelled-by-both'));
    }

    public function testItGoesOnceItsLastLabelIsRemoved(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));
        $labelled = $this->seedEntry($feed, 'old-labelled', $this->daysAgo(120));
        $work = $this->labelEntry($labelled, 'Work');
        $later = $this->labelEntry($labelled, 'Later');

        $this->entityManager->remove($work);
        $this->entityManager->flush();
        self::assertSame(0, $this->pruner->prune());

        $this->entityManager->remove($later);
        $this->entityManager->flush();
        self::assertSame(1, $this->pruner->prune());
        self::assertNull($this->findByGuid($feed, 'old-labelled'));
    }

    public function testASavedPageStaysWhileItIsLabelledAndGoesAfterwards(): void
    {
        $saved = new Feed('saved:9003');
        $saved->setSourceFormat(SourceFormat::SAVED);
        $this->entityManager->persist($saved);
        $this->entityManager->flush();
        $label = $this->labelEntry($this->seedEntry($saved, 'labelled', $this->clock->now()), 'Work');
        self::assertSame(0, $this->pruner->prune());

        $this->entityManager->remove($label);
        $this->entityManager->flush();

        self::assertSame(1, $this->pruner->prune());
    }

    public function testProtectionAppliesAcrossUsers(): void
    {
        $alice = new User('alice@example.com', $this->clock->now());
        $bob = new User('bob@example.com', $this->clock->now());
        $this->entityManager->persist($alice);
        $this->entityManager->persist($bob);

        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));
        $shared = $this->seedEntry($feed, 'shared', $this->daysAgo(200));

        $aliceRead = new EntryState($alice, $shared);
        $aliceRead->hide(new \DateTimeImmutable('2026-07-01 09:00:00'));
        $bobKept = new EntryState($bob, $shared);
        StateMarks::markKept($bobKept);
        $this->entityManager->persist($aliceRead);
        $this->entityManager->persist($bobKept);
        $this->entityManager->flush();

        self::assertSame(0, $this->pruner->prune());
        self::assertNotNull($this->findByGuid($feed, 'shared'));
    }

    public function testDeletingEntryRemovesItsStateRows(): void
    {
        $user = new User('reader@example.com', $this->clock->now());
        $this->entityManager->persist($user);

        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));
        $doomed = $this->seedEntry($feed, 'doomed', $this->daysAgo(200));
        $state = new EntryState($user, $doomed);
        $state->hide(new \DateTimeImmutable('2026-07-01 09:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        self::assertSame(1, $this->pruner->prune());
        self::assertCount(0, $this->entityManager->getRepository(EntryState::class)->findAll());
    }

    public function testEntryWithoutPublishedAtUsesCreatedAt(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));
        $undatedCreatedAt = $this->daysAgo(200);
        $undated = new Entry($feed, 'undated', null, 'No date', $undatedCreatedAt, $undatedCreatedAt);
        $this->entityManager->persist($undated);
        $this->entityManager->flush();

        self::assertSame(1, $this->pruner->prune());
    }

    public function testRecentUndatedEntrySurvives(): void
    {
        $feed = new Feed('https://example.com/feed');
        $this->entityManager->persist($feed);
        $freshCreatedAt = $this->daysAgo(2);
        $fresh = new Entry($feed, 'fresh-undated', null, 'No date', $freshCreatedAt, $freshCreatedAt);
        $this->entityManager->persist($fresh);
        $this->entityManager->flush();

        self::assertSame(0, $this->pruner->prune());
    }

    public function testAPurgedEntrysLinkGoesAfterTheGrace(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR);
        $stale = $this->seedEntry($feed, 'stale', $this->daysAgo(100));
        $this->entityManager->persist(new LinkCard($stale, 0, $this->linkCreated('https://gone.example/a', 2)));
        $this->entityManager->flush();

        self::assertSame(1, $this->pruner->prune());
        self::assertSame(['https://gone.example/a'], $this->linkUrls(), 'the prune that orphans a link only marks it');
        $this->clock->modify('+1 day +1 minute');
        $this->pruner->prune();

        self::assertSame([], $this->linkUrls());
    }

    public function testALinkAWriterReusesBetweenTwoPrunesStays(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR);
        $stale = $this->seedEntry($feed, 'stale', $this->daysAgo(100));
        $this->entityManager->persist(new LinkCard($stale, 0, $this->linkCreated('https://reused.example/a', 2)));
        $this->entityManager->flush();
        $this->pruner->prune();
        $this->clock->modify('+1 day +1 minute');

        $this->linkCreated('https://reused.example/a', 0);
        $this->pruner->prune();

        self::assertSame(['https://reused.example/a'], $this->linkUrls());
    }

    public function testALinkAnotherCardUsesStays(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR);
        $stale = $this->seedEntry($feed, 'stale', $this->daysAgo(100));
        $kept = $this->seedEntry($feed, 'kept', $this->clock->now());
        $link = $this->linkCreated('https://shared.example/a', 2);
        $this->entityManager->persist(new LinkCard($stale, 0, $link));
        $this->entityManager->persist(new LinkCard($kept, 0, $link));
        $this->entityManager->flush();

        $this->pruner->prune();

        self::assertSame(['https://shared.example/a'], $this->linkUrls());
    }

    public function testALinkAQuoteUsesStays(): void
    {
        $feed = $this->feedWithEntries(self::FLOOR);
        $stale = $this->seedEntry($feed, 'stale', $this->daysAgo(100));
        $quoting = $this->seedEntry($feed, 'quoting', $this->clock->now());
        $link = $this->linkCreated('https://quoted.example/a', 2);
        $this->entityManager->persist(new LinkCard($stale, 0, $link));
        $quoting->shareQuotedPost(
            new QuotedPostContent('https://q.example/1', 'Q', 'q.example', null, null, '', [], null),
            $link,
        );
        $this->entityManager->flush();

        $this->pruner->prune();

        self::assertSame(['https://quoted.example/a'], $this->linkUrls());
    }

    public function testAFreshUnreferencedLinkStays(): void
    {
        $this->linkCreated('https://fresh.example/a', 0);

        $this->pruner->prune();
        $this->clock->modify('+23 hours');
        $this->pruner->prune();

        self::assertSame(['https://fresh.example/a'], $this->linkUrls());
    }

    public function testAnOpenedPageAndItsSummaryGoThirtyDaysAfterItWasLastOpened(): void
    {
        $reader = $this->user('opened-pages@example.com');
        foreach ([29, 31] as $days) {
            $page = OpenedPages::store(
                $this->entityManager,
                $reader,
                sprintf('https://example.com/opened-%d-days-ago', $days),
                $this->daysAgo($days),
            );
            $this->entityManager->persist(ArticleSummary::forTarget(
                $reader,
                SummaryTarget::forOpenedPage($page),
                sprintf('Of the page opened %d days ago.', $days),
                null,
                $this->clock->now(),
            ));
        }
        $this->entityManager->flush();

        self::assertSame(0, $this->pruner->prune());

        $connection = $this->entityManager->getConnection();
        self::assertSame(
            ['https://example.com/opened-29-days-ago'],
            $connection->fetchFirstColumn('SELECT url FROM opened_page'),
        );
        self::assertSame(
            ['Of the page opened 29 days ago.'],
            $connection->fetchFirstColumn('SELECT text FROM article_summary'),
        );
    }

    private function linkCreated(string $url, int $daysAgo): SharedLink
    {
        $link = PostEnrichers::sharedLinkWriter(
            $this->entityManager,
            new MockClock($this->daysAgo($daysAgo)),
        )->ensureLink(new LinkCardContent($url, 'Card', null, null, 'example'), null);

        return $link;
    }

    /** @return list<mixed> */
    private function linkUrls(): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn('SELECT url FROM shared_link ORDER BY url');
    }

    public function testItemSurvivesWhileACopyRemains(): void
    {
        $prunedFeed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));
        $keptFeed = $this->feedWithEntries(0);
        $prunedCopy = $this->seedEntry($prunedFeed, LemmyPostEntries::PAGE, $this->daysAgo(120));
        $keptCopy = $this->seedEntry($keptFeed, LemmyPostEntries::PAGE, $this->daysAgo(5));
        $this->persistEngagedItem($prunedCopy, $keptCopy);

        self::assertSame(1, $this->pruner->prune());

        self::assertSame(
            ['canonical_item' => 1, 'discussion_vote' => 1, 'social_like' => 1, 'lemmy_post' => 1],
            $this->countItemRows(),
        );
    }

    public function testLastCopyPrunedRemovesItem(): void
    {
        $firstFeed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));
        $secondFeed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));
        $this->persistEngagedItem(
            $this->seedEntry($firstFeed, LemmyPostEntries::PAGE, $this->daysAgo(120)),
            $this->seedEntry($secondFeed, LemmyPostEntries::PAGE, $this->daysAgo(120)),
        );

        self::assertSame(2, $this->pruner->prune());

        self::assertSame(
            ['canonical_item' => 0, 'discussion_vote' => 0, 'social_like' => 0, 'lemmy_post' => 0],
            $this->countItemRows(),
        );
    }

    public function testAnUnreferencedItemOlderThanADayGoes(): void
    {
        $this->persistItemCreatedAt($this->daysAgo(1)->modify('-1 minute'));

        self::assertSame(0, $this->pruner->prune());

        self::assertSame(0, $this->countItemRows()['canonical_item']);
    }

    public function testAnUnreferencedItemYoungerThanADayStaysForTheIngestStillLinkingIt(): void
    {
        $this->persistItemCreatedAt($this->daysAgo(1)->modify('+1 minute'));

        $this->pruner->prune();

        self::assertSame(1, $this->countItemRows()['canonical_item']);
    }

    private function persistItemCreatedAt(\DateTimeImmutable $createdAt): void
    {
        $this->entityManager->persist(new CanonicalItem(CanonicalItemKind::Lemmy, LemmyPostEntries::PAGE, $createdAt));
        $this->entityManager->flush();
    }

    /** One item the copies share, with a vote, a like and its Lemmy post row. */
    private function persistEngagedItem(Entry ...$copies): void
    {
        $item = new CanonicalItem(CanonicalItemKind::Lemmy, LemmyPostEntries::PAGE, $this->daysAgo(200));
        $this->entityManager->persist($item);
        foreach ($copies as $copy) {
            $copy->linkTo($item);
        }
        $user = new User('voter@example.com', $this->clock->now());
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $account = SocialAccounts::lemmyOf($user);
        $this->entityManager->persist($account);
        $this->entityManager->persist(new DiscussionVote($user, $item, $account, VoteScore::Up, $this->clock->now()));
        $this->entityManager->persist(new SocialLike($user, $item, $account, '42', $this->clock->now()));
        LemmyPostEntries::storeCommunity(
            $this->entityManager,
            $item,
            PostCommunity::fromIdentityAndUrl('technology@lemmy.world', 'https://lemmy.world/c/technology'),
        );
    }

    /** @return array<string, int> rows per table that hangs off a canonical item */
    private function countItemRows(): array
    {
        $connection = $this->entityManager->getConnection();
        $counts = [];
        foreach (['canonical_item', 'discussion_vote', 'social_like', 'lemmy_post'] as $table) {
            $count = $connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
            self::assertIsNumeric($count);
            $counts[$table] = (int) $count;
        }

        return $counts;
    }

    public function testNothingToPruneReturnsZero(): void
    {
        self::assertSame(0, $this->pruner->prune());
    }

    public function testASavedFeedKeepsOnlyWhatSomeoneStillFlagsHoweverNew(): void
    {
        $user = new User('prune-saved@example.com', $this->clock->now());
        $this->entityManager->persist($user);
        $saved = new Feed('saved:9001');
        $saved->setSourceFormat(SourceFormat::SAVED);
        $this->entityManager->persist($saved);
        $otherSaved = new Feed('saved:9002');
        $otherSaved->setSourceFormat(SourceFormat::SAVED);
        $this->entityManager->persist($otherSaved);
        $this->entityManager->flush();
        $kept = $this->persistEntry($saved, 'kept', $this->clock->now());
        $unfavourited = $this->persistEntry($saved, 'unfavourited', $this->clock->now());
        $this->persistEntry($otherSaved, 'unkept', $this->clock->now());
        $state = new EntryState($user, $kept);
        StateMarks::markKept($state);
        $this->entityManager->persist($state);
        $this->entityManager->persist(new EntryState($user, $unfavourited));
        $this->entityManager->flush();

        self::assertSame(2, $this->pruner->prune());
        $this->entityManager->clear();

        self::assertNotNull($this->findByGuid($saved, 'kept'));
        self::assertNull($this->findByGuid($saved, 'unfavourited'));
        self::assertNull($this->findByGuid($otherSaved, 'unkept'));
    }

    public function testCapsEntriesPerFeedKeepingNewestAndProtected(): void
    {
        $cap = self::CAP_ABOVE_THE_FLOOR;
        $pruner = $this->prunerWithCap($cap);

        $user = new User('reader@example.com', $this->clock->now());
        $this->entityManager->persist($user);

        // `$cap` recent filler entries hold the feed at the cap, so the two
        // older entries below both fall beyond the boundary.
        $feed = $this->feedWithEntries($cap, $this->daysAgo(1));
        $this->seedEntry($feed, 'old-unprotected', $this->daysAgo(3));
        $protected = $this->seedEntry($feed, 'old-protected', $this->daysAgo(2));

        // One of the two is kept, so it survives despite being beyond the cap;
        // its unprotected sibling is the only entry this prune may delete.
        $keptState = new EntryState($user, $protected);
        StateMarks::markKept($keptState);
        $this->entityManager->persist($keptState);
        $this->entityManager->flush();

        self::assertSame(1, $pruner->prune());
        self::assertNull($this->findByGuid($feed, 'old-unprotected'));
        self::assertNotNull($this->findByGuid($feed, 'old-protected'));
    }

    /**
     * A read-but-not-favorited-or-kept entry is not protected: only
     * favoriting or keeping guards an entry, so the cap pass must still
     * delete it once it falls beyond the cap.
     */
    public function testCapPassDeletesEntryWithOnlyAReadState(): void
    {
        $cap = self::CAP_ABOVE_THE_FLOOR;
        $pruner = $this->prunerWithCap($cap);

        $user = new User('reader@example.com', $this->clock->now());
        $this->entityManager->persist($user);

        // `$cap` recent filler entries hold the feed at the cap, so the
        // older entry below falls beyond the boundary.
        $feed = $this->feedWithEntries($cap, $this->daysAgo(1));
        $oldest = $this->seedEntry($feed, 'oldest', $this->daysAgo(2));

        $readState = new EntryState($user, $oldest);
        $readState->hide(new \DateTimeImmutable('2026-07-01 09:00:00'));
        $this->entityManager->persist($readState);
        $this->entityManager->flush();

        self::assertSame(1, $pruner->prune());
        self::assertNull($this->findByGuid($feed, 'oldest'));
    }

    /**
     * A protected entry still takes one of the newest `keep` ranking slots rather than standing outside the ranking,
     * so a favorite above `$cap + 1` older entries leaves two of them past the cap, not one.
     */
    public function testProtectedNewestEntryStillOccupiesARankingSlot(): void
    {
        $cap = self::CAP_ABOVE_THE_FLOOR;
        $pruner = $this->prunerWithCap($cap);

        $user = new User('reader@example.com', $this->clock->now());
        $this->entityManager->persist($user);

        // `$cap + 1` same-day entries, tie-broken by id, under one strictly newer favorite.
        $feed = $this->feedWithEntries($cap + 1, $this->daysAgo(2));
        $favorite = $this->seedEntry($feed, 'favorite-newest', $this->daysAgo(1));

        $favoriteState = new EntryState($user, $favorite);
        StateMarks::markFavorite($favoriteState);
        $this->entityManager->persist($favoriteState);
        $this->entityManager->flush();

        self::assertSame(2, $pruner->prune());
        $expected = array_merge(['favorite-newest'], self::entryGuids(2, $cap));
        self::assertEqualsCanonicalizing($expected, $this->remainingGuids($feed));
    }

    public function testFeedAtOrUnderCapIsUntouched(): void
    {
        $cap = self::CAP_ABOVE_THE_FLOOR;
        $pruner = $this->prunerWithCap($cap);

        $atTheCap = $this->feedWithEntries($cap, $this->daysAgo(1));
        $underTheCap = $this->feedWithEntries($cap - 1, $this->daysAgo(1));

        self::assertSame(0, $pruner->prune());
        self::assertCount($cap, $this->findAllEntries($atTheCap));
        self::assertCount($cap - 1, $this->findAllEntries($underTheCap));
    }

    public function testPruningTheLastEntryOfACompletedRunAlsoDropsTheRun(): void
    {
        $user = new User('reader@example.com', $this->clock->now());
        $this->entityManager->persist($user);

        $feed = $this->feedWithEntries(self::FLOOR, $this->daysAgo(5));
        $doomed = $this->seedEntry($feed, 'doomed', $this->daysAgo(200));

        $run = new RecommendationRun($user, $this->clock->now());
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete($this->clock->now());
        $this->entityManager->persist($run);
        $this->entityManager->persist(new RecommendationItem($run, $doomed, 1, 'because'));
        $this->entityManager->flush();
        $runId = $run->getId();

        // The run left empty by the doomed entry's deletion is bookkeeping,
        // not an entry: it must not inflate the count the refresh summary
        // shows the user. Only the entry counts toward the total.
        $pruned = $this->pruner->prune();
        $this->entityManager->clear();

        self::assertSame(1, $pruned);
        self::assertNull($this->entityManager->getRepository(RecommendationRun::class)->find($runId));
    }

    /**
     * The run-deletion count must never leak into the entry count: a refresh
     * that removes zero entries but leaves several runs empty (their items'
     * entries pruned in an earlier pass) reports zero, not the run count.
     */
    public function testEmptyRunsAloneReportZeroPruned(): void
    {
        $user = new User('reader@example.com', $this->clock->now());
        $this->entityManager->persist($user);

        for ($index = 0; $index < 3; $index++) {
            $run = new RecommendationRun($user, $this->clock->now());
            $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
            $run->complete($this->clock->now());
            $this->entityManager->persist($run);
        }
        $this->entityManager->flush();

        $pruned = $this->pruner->prune();

        self::assertSame(0, $pruned);
    }

    public function testARunningRunWithNoItemsSurvivesPruning(): void
    {
        $user = new User('reader@example.com', $this->clock->now());
        $this->entityManager->persist($user);
        $run = new RecommendationRun($user, $this->clock->now());
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $runId = $run->getId();
        $this->entityManager->clear();

        $this->pruner->prune();
        $this->entityManager->clear();

        self::assertNotNull($this->entityManager->getRepository(RecommendationRun::class)->find($runId));
    }

    /**
     * A `maxEntriesPerFeed` set below the floor is raised to it, which also keeps `rankBoundaryBeyond()`
     * from turning a `keep` of 0 into a negative `setFirstResult()`.
     */
    public function testCapBelowTheFloorIsClampedToTheFloor(): void
    {
        $pruner = $this->prunerWithCap(0);

        $feed = $this->feedWithEntries(self::FLOOR + 5, $this->daysAgo(1));

        self::assertSame(5, $pruner->prune());
        self::assertCount(self::FLOOR, $this->findAllEntries($feed));
    }

    /** Ranked across all feeds, the cap would reach into the older feed or put the boundary inside the newer one. */
    public function testCapIsPerFeedNotGlobal(): void
    {
        $cap = self::CAP_ABOVE_THE_FLOOR;
        $pruner = $this->prunerWithCap($cap);

        $newerFeedAtTheCap = $this->feedWithEntries($cap, $this->daysAgo(1));
        $overTheCap = $this->feedWithEntries($cap + 1, $this->daysAgo(2));
        $olderFeedAtTheCap = $this->feedWithEntries($cap, $this->daysAgo(3));

        self::assertSame(1, $pruner->prune());
        self::assertEqualsCanonicalizing(self::entryGuids(1, $cap), $this->remainingGuids($overTheCap));
        self::assertCount($cap, $this->findAllEntries($newerFeedAtTheCap));
        self::assertCount($cap, $this->findAllEntries($olderFeedAtTheCap));
    }
}
