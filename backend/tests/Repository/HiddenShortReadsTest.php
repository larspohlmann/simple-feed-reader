<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Entity\Rule;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\TrendingStory;
use App\Entity\User;
use App\Entity\YourStreamEntry;
use App\Enum\EntryView;
use App\Enum\RecommendationEngineKind;
use App\Enum\TrendingWindow;
use App\Repository\EntryListPage;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\EntryQuery;
use App\Repository\EntrySearchQuery;
use App\Repository\EntryStateRepository;
use App\Repository\ForYouFeedQuery;
use App\Repository\LabelRepository;
use App\Repository\LabelScope;
use App\Repository\ReadingHistoryRepository;
use App\Repository\RecommendationFeedRow;
use App\Repository\RecommendationItemRepository;
use App\Repository\RelatedStoryEntryListRepository;
use App\Repository\RelatedStoryExclusion;
use App\Repository\RelatedStoryListQuery;
use App\Repository\SavedSearchEntryRepository;
use App\Repository\SavedSearchListQuery;
use App\Repository\SubscriptionEntryCountRepository;
use App\Repository\TitledEntry;
use App\Repository\TrendingStoryEntryListRepository;
use App\Repository\TrendingStoryListQuery;
use App\Repository\UnreadCountRepository;
use App\Repository\YourStreamEntryRepository;
use App\Service\Library\Label\DigestSource\LabelDigestSource;
use App\Service\Library\Search\DigestSource\SavedSearchDigestSource;
use App\Service\Library\Search\Model\SearchTermsModel;
use App\Service\Outbound\Mail\Digest\DigestSource\DigestSourceInterface;
use App\Tests\DbTestCase;
use App\Tests\Support\HidesShorts;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\RequiresServices;
use App\Tests\Support\StateMarks;
use App\Tests\Support\TrendingFixtures;

/** Every read leaves a Short out for the reader who hides Shorts, and for that reader only. */
final class HiddenShortReadsTest extends DbTestCase
{
    use HidesShorts;
    use MutesEntries;
    use NamesLabels;
    use RequiresServices;

    private const string AT = '2026-11-29 12:00:00';

    private User $reader;

    private User $other;

    private Feed $feed;

    private Entry $short;

    private Entry $video;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = new User('hidden-shorts@example.com', new \DateTimeImmutable(self::AT));
        $this->other = new User('hidden-shorts-other@example.com', new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->reader);
        $this->entityManager->persist($this->other);
        $this->feed = $this->persistFeed('https://hidden-shorts.example/feed.xml');
        $this->subscribe($this->reader, $this->feed);
        $this->subscribe($this->other, $this->feed);
        $this->short = $this->persistShort($this->feed, 'Election short');
        $this->video = $this->persistEntry($this->feed, 'Election video');
    }

    public function testAllItems(): void
    {
        $this->assertOnlyTheHidingReaderMissesTheShort(
            fn (User $user): array => $this->listIds(new EntryQuery($user->requireId())),
        );
    }

    public function testUnread(): void
    {
        $this->assertOnlyTheHidingReaderMissesTheShort(
            fn (User $user): array => $this->listIds(new EntryQuery($user->requireId(), EntryView::Unread)),
        );
    }

    public function testATag(): void
    {
        $tagIds = [];
        foreach ([$this->reader, $this->other] as $user) {
            $tag = new Tag($user, 'videos');
            $this->entityManager->persist($tag);
            $this->findSubscription($user)->addTag($tag);
            $this->entityManager->flush();
            $tagIds[$user->requireId()] = $tag->requireId();
        }

        $this->assertOnlyTheHidingReaderMissesTheShort(
            fn (User $user): array => $this->listIds(
                new EntryQuery($user->requireId(), tagId: $tagIds[$user->requireId()]),
            ),
        );
    }

    public function testSearch(): void
    {
        $this->assertOnlyTheHidingReaderMissesTheShort(
            fn (User $user): array => self::collectRowIds($this->entries()->searchForUser(
                new EntrySearchQuery($user->requireId(), SearchTermsModel::fromInput('election')),
            )),
        );
    }

    public function testRowsByIds(): void
    {
        $ids = [$this->short->requireId(), $this->video->requireId()];

        $this->assertOnlyTheHidingReaderMissesTheShort(
            fn (User $user): array => self::collectRowIds(
                $this->entries()->rowsByIdsForUser($user->requireId(), $ids),
            ),
        );
    }

    public function testASavedSearch(): void
    {
        $searchIds = $this->persistSavedSearches();
        $members = $this->requireFromContainer(SavedSearchEntryRepository::class);

        $this->assertOnlyTheHidingReaderMissesTheShort(
            static fn (User $user): array => self::collectRowIds($members->listMembers(
                new SavedSearchListQuery($user->requireId(), [$searchIds[$user->requireId()]]),
            )),
        );
        $this->assertOnlyTheHidingReaderCountsOneLess(
            static fn (User $user): int => $members->memberCountsBySavedSearch(
                $user->requireId(),
                [$searchIds[$user->requireId()]],
            )[$searchIds[$user->requireId()]],
        );
    }

    public function testALabelSetByARule(): void
    {
        $rules = $this->persistLabelingRules();
        $labels = $this->entityManager->getRepository(Label::class);
        self::assertInstanceOf(LabelRepository::class, $labels);

        $this->assertOnlyTheHidingReaderMissesTheShort(
            fn (User $user): array => $this->listIds(
                new EntryQuery($user->requireId(), EntryView::Labeled)->withLabelScope(
                    LabelScope::forLabel($this->labelNamed($user, 'Politics')->requireId()),
                ),
            ),
        );
        $this->assertOnlyTheHidingReaderCountsOneLess(
            static fn (User $user): int => $labels->countByRuleForUser(
                $user->requireId(),
            )[$rules[$user->requireId()]->requireId()],
        );
    }

    public function testViewed(): void
    {
        foreach ([$this->reader, $this->other] as $user) {
            foreach ([$this->short, $this->video] as $entry) {
                $this->persistState($user, $entry, static function (EntryState $state): EntryState {
                    $state->markViewed(new \DateTimeImmutable(self::AT));

                    return $state;
                });
            }
        }
        $history = $this->requireFromContainer(ReadingHistoryRepository::class);
        $states = $this->requireFromContainer(EntryStateRepository::class);

        $this->assertOnlyTheHidingReaderMissesTheShort(
            fn (User $user): array => $this->listIds(new EntryQuery($user->requireId(), EntryView::Viewed)),
        );
        $this->assertOnlyTheHidingReaderMissesTheShort(
            static fn (User $user): array => array_map(
                static fn (TitledEntry $line): int => $line->entry->requireId(),
                $history->viewed($user->requireId(), 10),
            ),
        );
        $this->assertOnlyTheHidingReaderCountsOneLess(
            static fn (User $user): int => $states->stateCountsForUser($user->requireId())['viewed'],
        );
    }

    public function testForYou(): void
    {
        $this->recommendBothTo($this->reader);
        $this->recommendBothTo($this->other);
        $items = $this->entityManager->getRepository(RecommendationItem::class);
        self::assertInstanceOf(RecommendationItemRepository::class, $items);

        $this->assertOnlyTheHidingReaderMissesTheShort(
            static fn (User $user): array => array_map(
                static fn (RecommendationFeedRow $row): int => $row->row->entry->requireId(),
                $items->listForYou(new ForYouFeedQuery($user, null, 50), null),
            ),
        );
        $this->assertOnlyTheHidingReaderCountsOneLess(
            static fn (User $user): int => $items->countForYou($user->requireId()),
        );
    }

    public function testYourStream(): void
    {
        foreach ([$this->reader, $this->other] as $user) {
            foreach ([$this->short, $this->video] as $entry) {
                $this->entityManager->persist(
                    new YourStreamEntry($user, $entry, new \DateTimeImmutable(self::AT), 1.0, 'stem'),
                );
            }
        }
        $this->entityManager->flush();
        $members = $this->requireFromContainer(YourStreamEntryRepository::class);

        $this->assertOnlyTheHidingReaderMissesTheShort(
            static fn (User $user): array => self::collectRowIds(
                $members->listMembers($user->requireId(), new EntryListPage()),
            ),
        );
        $this->assertOnlyTheHidingReaderCountsOneLess(
            static fn (User $user): int => $members->countMembersAndUnread($user->requireId())->entryCount,
        );
    }

    public function testATrendingStory(): void
    {
        $stories = $this->persistStories();
        $members = $this->requireFromContainer(TrendingStoryEntryListRepository::class);
        $buildQuery = static fn (User $user): TrendingStoryListQuery => new TrendingStoryListQuery(
            $user->requireId(),
            $stories[$user->requireId()]->requireId(),
        );

        $this->assertOnlyTheHidingReaderMissesTheShort(
            static fn (User $user): array => self::collectRowIds($members->listMembers($buildQuery($user))),
        );
        $this->assertOnlyTheHidingReaderCountsOneLess(
            static fn (User $user): int => $members->countSourcesAndShares($buildQuery($user))->outletCount,
        );
    }

    public function testRelatedStories(): void
    {
        $stories = $this->persistStories();
        $members = $this->requireFromContainer(RelatedStoryEntryListRepository::class);
        $buildQuery = static fn (User $user): RelatedStoryListQuery => new RelatedStoryListQuery(
            $user->requireId(),
            [$stories[$user->requireId()]->requireId()],
            new RelatedStoryExclusion(null, null, null, null, null),
        );

        $this->assertOnlyTheHidingReaderMissesTheShort(
            static fn (User $user): array => self::collectRowIds($members->listMembers($buildQuery($user))),
        );
        $this->assertOnlyTheHidingReaderCountsOneLess(
            static fn (User $user): int => $members->countMembers($buildQuery($user)),
        );
    }

    public function testUnreadCounts(): void
    {
        $this->assertOnlyTheHidingReaderCountsOneLess($this->countUnread(...));
    }

    public function testEntryCounts(): void
    {
        $counts = $this->requireFromContainer(SubscriptionEntryCountRepository::class);

        $this->assertOnlyTheHidingReaderCountsOneLess(
            fn (User $user): int => $counts->forUser(
                $user->requireId(),
            )[$this->findSubscription($user)->requireId()],
        );
    }

    public function testTheLabelDigest(): void
    {
        foreach ($this->persistLabelingRules() as $rule) {
            $rule->setIncludeInDigest(true);
        }
        $this->entityManager->flush();

        $this->assertOnlyTheHidingReaderMissesTheShort(
            fn (User $user): array => $this->findDigestIds(LabelDigestSource::class, $user),
        );
    }

    public function testTheSavedSearchDigest(): void
    {
        $this->persistSavedSearches();

        $this->assertOnlyTheHidingReaderMissesTheShort(
            fn (User $user): array => $this->findDigestIds(SavedSearchDigestSource::class, $user),
        );
    }

    public function testAFavoritedCopyOfAHiddenShortStays(): void
    {
        $playlist = $this->persistFeed('https://hidden-shorts-playlist.example/feed.xml');
        $this->subscribe($this->reader, $playlist);
        $listed = $this->persistShortCopy($this->feed);
        $favorited = $this->persistShortCopy($playlist);
        $this->persistState($this->reader, $favorited, StateMarks::markFavorite(...));
        $query = new EntryQuery($this->reader->requireId());

        self::assertContains($listed->requireId(), $this->listIds($query));
        self::assertNotContains($favorited->requireId(), $this->listIds($query));

        $this->hideShorts($this->reader);

        self::assertEqualsCanonicalizing(
            [$this->video->requireId(), $favorited->requireId()],
            $this->listIds($query),
        );
    }

    public function testAnUnreadShortComesBackUnread(): void
    {
        $before = $this->countUnread($this->reader);

        $this->hideShorts($this->reader);
        self::assertSame($before - 1, $this->countUnread($this->reader));

        $this->showShorts($this->reader);
        self::assertSame($before, $this->countUnread($this->reader));
    }

    /** @param \Closure(User): list<int> $readIds */
    private function assertOnlyTheHidingReaderMissesTheShort(\Closure $readIds): void
    {
        $both = [$this->short->requireId(), $this->video->requireId()];

        $this->hideShorts($this->reader);
        self::assertSame([$this->video->requireId()], $readIds($this->reader));
        self::assertEqualsCanonicalizing($both, $readIds($this->other));

        $this->showShorts($this->reader);
        self::assertEqualsCanonicalizing($both, $readIds($this->reader));
    }

    /** @param \Closure(User): int $count counts the Short and the video */
    private function assertOnlyTheHidingReaderCountsOneLess(\Closure $count): void
    {
        $this->hideShorts($this->reader);
        self::assertSame(1, $count($this->reader));
        self::assertSame(2, $count($this->other));

        $this->showShorts($this->reader);
        self::assertSame(2, $count($this->reader));
    }

    /** @return array<int, int> each reader's search holding both entries, by user id */
    private function persistSavedSearches(): array
    {
        $searchIds = [];
        foreach ([$this->reader, $this->other] as $user) {
            $search = new SavedSearch($user, 'election', false);
            $search->setIncludeInDigest(true);
            $this->entityManager->persist($search);
            foreach ([$this->short, $this->video] as $entry) {
                $this->entityManager->persist(
                    new SavedSearchEntry($search, $entry, new \DateTimeImmutable(self::AT)),
                );
            }
            $this->entityManager->flush();
            $searchIds[$user->requireId()] = $search->requireId();
        }

        return $searchIds;
    }

    /** @return array<int, Rule> each reader's rule that labelled both entries, by user id */
    private function persistLabelingRules(): array
    {
        $rules = [];
        foreach ([$this->reader, $this->other] as $user) {
            $label = $this->labelNamed($user, 'Politics');
            $rule = $this->persistLabelingRule($label, 'election');
            $this->attachLabelByRule($label, $this->short, $rule);
            $this->attachLabelByRule($label, $this->video, $rule);
            $rules[$user->requireId()] = $rule;
        }

        return $rules;
    }

    /**
     * The video moves to a feed of its own, so that each of the two is one source.
     *
     * @return array<int, TrendingStory> each reader's story of both entries, by user id
     */
    private function persistStories(): array
    {
        $videoFeed = $this->persistFeed('https://hidden-shorts-video.example/feed.xml');
        $this->video = $this->persistEntry($videoFeed, 'Election video');
        $stories = [];
        foreach ([$this->reader, $this->other] as $user) {
            $this->subscribe($user, $videoFeed);
            $stories[$user->requireId()] = new TrendingFixtures($this->entityManager, $user)
                ->story(TrendingWindow::Day, self::AT, $this->short, $this->video);
        }
        $this->entityManager->flush();

        return $stories;
    }

    private function recommendBothTo(User $user): void
    {
        $run = new RecommendationRun($user, new \DateTimeImmutable('2026-11-29 09:00:00'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-11-29 09:05:00'));
        $this->entityManager->persist($run);
        $this->entityManager->persist(new RecommendationItem($run, $this->short, 1, 'reason'));
        $this->entityManager->persist(new RecommendationItem($run, $this->video, 2, 'reason'));
        $this->entityManager->flush();
    }

    private function persistShortCopy(Feed $feed): Entry
    {
        $published = new \DateTimeImmutable('2026-11-29 11:00:00');
        $url = 'https://www.youtube.com/shorts/dQw4w9WgXcQ';
        $copy = new Entry($feed, 'copy', $url, 'One short', $published, $published, hash('sha256', $url));
        $copy->getLocation()->markShort();
        $this->entityManager->persist($copy);
        $this->entityManager->flush();

        return $copy;
    }

    private function findSubscription(User $user): Subscription
    {
        $subscription = $this->entityManager->getRepository(Subscription::class)
            ->findOneBy(['user' => $user, 'feed' => $this->feed]);
        self::assertInstanceOf(Subscription::class, $subscription);

        return $subscription;
    }

    private function countUnread(User $user): int
    {
        return $this->requireFromContainer(UnreadCountRepository::class)
            ->perSubscription($user->requireId())[$this->findSubscription($user)->requireId()];
    }

    /**
     * @param class-string<DigestSourceInterface> $sourceClass
     *
     * @return list<int>
     */
    private function findDigestIds(string $sourceClass, User $user): array
    {
        $sections = $this->requireFromContainer($sourceClass)
            ->findSections($user->requireId(), new \DateTimeImmutable('2026-11-01 00:00:00'));
        self::assertCount(1, $sections);

        return $sections[0]->entryIds;
    }

    private function entries(): EntryListRepository
    {
        return $this->requireFromContainer(EntryListRepository::class);
    }

    /** @return list<int> */
    private function listIds(EntryQuery $query): array
    {
        return self::collectRowIds($this->entries()->listForUser($query));
    }

    /**
     * @param list<EntryListRow> $rows
     *
     * @return list<int>
     */
    private static function collectRowIds(array $rows): array
    {
        return array_map(static fn (EntryListRow $row): int => $row->entry->requireId(), $rows);
    }
}
