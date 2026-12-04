<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Recommendation\Pool;

use App\Entity\CanonicalItem;
use App\Entity\Entry;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\LinkCardContent;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\VoteScore;
use App\Repository\LinkCardRepository;
use App\Service\Curation\Recommendation\Pool\Model\CandidatePoolRequestModel;
use App\Service\Curation\Recommendation\Pool\RecommendationCandidateLoader;
use App\Tests\DbTestCase;
use App\Tests\Support\LikedPostFixtures;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\StateMarks;

final class RecommendationCandidateLoaderTest extends DbTestCase
{
    private User $user;
    private Feed $feed;
    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('candidates@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);

        $this->feed = new Feed('https://example.com/feed.xml');
        $this->feed->setTitle('Example');
        $this->entityManager->persist($this->feed);

        $this->subscription = new Subscription(
            $this->user,
            $this->feed,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
        );
        $this->entityManager->persist($this->subscription);

        $this->entityManager->flush();
    }

    public function testAReadHiddenEntryStaysACandidate(): void
    {
        // A read entry stays in the pool: excluding read entries emptied it as soon as the reader caught up, and the
        // run finished with zero picks.
        $readByFlag = $this->entry('read-by-flag', '2026-07-10T00:00:00Z');
        $state = new EntryState($this->user, $readByFlag);
        $state->hide(new \DateTimeImmutable('2026-07-01 09:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([$readByFlag->getId()], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testEntriesAtOrBeforeTheMarkedReadWatermarkStayCandidates(): void
    {
        // "Mark all read" is a bulk convenience that sets the watermark to now, so excluding entries under it emptied
        // the pool.
        $this->subscription->setMarkedReadUntil(new \DateTimeImmutable('2026-07-12T00:00:00Z'));

        $beforeWatermark = $this->entry('before-watermark', '2026-07-11T00:00:00Z');
        $afterWatermark = $this->entry('after-watermark', '2026-07-13T00:00:00Z');

        $this->entityManager->flush();

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertEqualsCanonicalizing(
            [$beforeWatermark->getId(), $afterWatermark->getId()],
            array_map(static fn ($line) => $line->entryId, $lines),
        );
    }

    public function testAnUnreadFavoritedEntryIsExcluded(): void
    {
        $favorited = $this->entry('favorited', '2026-07-10T00:00:00Z');
        $state = new EntryState($this->user, $favorited);
        StateMarks::markFavorite($state);
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testAnUnreadKeptEntryIsExcluded(): void
    {
        $kept = $this->entry('kept-entry', '2026-07-10T00:00:00Z');
        $state = new EntryState($this->user, $kept);
        StateMarks::markKept($state);
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testAnUnreadSharedEntryIsExcluded(): void
    {
        $shared = $this->entry('shared-entry', '2026-07-10T00:00:00Z');
        $this->entityManager->persist(
            new EntryShare($this->user, $shared, new \DateTimeImmutable('2026-07-11T00:00:00Z')),
        );
        $this->entityManager->flush();

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testAnUnreadLikedPostIsExcluded(): void
    {
        $liked = $this->entry('liked-post', '2026-07-10T00:00:00Z');
        $this->likeAs($this->user, $liked);

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testALocallyLikedEntryIsNoCandidate(): void
    {
        $liked = $this->entry('locally-liked', '2026-07-10T00:00:00Z');
        $state = new EntryState($this->user, $liked);
        StateMarks::markLiked($state, new \DateTimeImmutable('2026-07-11T00:00:00Z'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testAnUnreadUpvotedPostIsExcluded(): void
    {
        $this->voteOn($this->entry('upvoted-post', '2026-07-10T00:00:00Z'), VoteScore::Up);

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testADownvotedPostStaysACandidate(): void
    {
        $downvoted = $this->entry('downvoted-post', '2026-07-10T00:00:00Z');
        $this->voteOn($downvoted, VoteScore::Down);

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([$downvoted->getId()], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testAnotherReadersLikeLeavesThePostACandidate(): void
    {
        $stranger = new User('stranger@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($stranger);
        $post = $this->entry('their-like', '2026-07-10T00:00:00Z');
        $this->likeAs($stranger, $post);

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([$post->getId()], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testAnEntryWithoutAnItemStaysACandidateBesideALikedPost(): void
    {
        $unlinked = $this->entry('no-item', '2026-07-10T00:00:00Z');
        $this->likeAs($this->user, $this->entry('liked-post', '2026-07-10T00:00:00Z'));

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([$unlinked->getId()], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testAnUnreadViewedEntryIsExcluded(): void
    {
        $viewed = $this->entry('viewed-entry', '2026-07-10T00:00:00Z');
        $state = new EntryState($this->user, $viewed);
        $state->markViewed(new \DateTimeImmutable('2026-07-10T01:00:00Z'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testAContinuationIsNoCandidateButAReplyToAnotherAuthorIs(): void
    {
        $post = $this->entry('post', '2026-07-10T00:00:00Z');
        $this->entry('continuation', '2026-07-10T00:00:00Z')->setParent($post);
        $reply = $this->entry('reply', '2026-07-10T00:00:00Z');
        $this->answering($reply, 'https://mastodon.example/@bob/100');
        $this->entityManager->flush();

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());
        $candidateIds = array_map(static fn ($line) => $line->entryId, $lines);
        sort($candidateIds);

        self::assertSame([$post->getId(), $reply->getId()], $candidateIds);
    }

    public function testAnUnreadEntryWithNoStateRowIsReturned(): void
    {
        $noState = $this->entry('no-state', '2026-07-10T00:00:00Z');

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([$noState->getId()], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testAnUnreadEntryWithAllInteractionFlagsFalseIsReturned(): void
    {
        $untouched = $this->entry('untouched', '2026-07-10T00:00:00Z');
        $state = new EntryState($this->user, $untouched);
        StateMarks::clearFavorite($state);
        StateMarks::clearKept($state);
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([$untouched->getId()], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testReturnsTheUnreadCandidatesAsAMultiset(): void
    {
        $this->entry('older', '2026-07-10T00:00:00Z');
        $this->entry('newer', '2026-07-11T00:00:00Z');

        // load() selects the newest N and then shuffles them, so only membership and count are the contract.
        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertEqualsCanonicalizing(
            ['newer', 'older'],
            array_map(static fn ($line) => $line->title, $lines),
        );
    }

    public function testPoolSizeCapsTheListToTheNewestCandidates(): void
    {
        $this->entry('a', '2026-07-10T00:00:00Z');
        $this->entry('b', '2026-07-11T00:00:00Z');
        $this->entry('c', '2026-07-12T00:00:00Z');

        $lines = $this->loader()->load($this->userId(), $this->poolRequest(poolSize: 2));

        // The selection is still the newest $poolSize; the oldest ('a') is
        // outside the newest-2 window and never appears, whatever the shuffle
        // does to the order of the survivors.
        self::assertCount(2, $lines);
        self::assertEqualsCanonicalizing(
            ['c', 'b'],
            array_map(static fn ($line) => $line->title, $lines),
        );
    }

    public function testTheSameSeedProducesTheSameOrderTwice(): void
    {
        foreach (range(1, 8) as $index) {
            $this->entry('entry-' . $index, sprintf('2026-07-%02dT00:00:00Z', 10 + $index));
        }

        $first = $this->loader()->load($this->userId(), $this->poolRequest(orderSeed: 4242));
        $second = $this->loader()->load($this->userId(), $this->poolRequest(orderSeed: 4242));

        self::assertSame(
            array_map(static fn ($line) => $line->title, $first),
            array_map(static fn ($line) => $line->title, $second),
        );
    }

    public function testAFixedSeedReordersTheNewestFirstInput(): void
    {
        foreach (range(1, 8) as $index) {
            $this->entry('entry-' . $index, sprintf('2026-07-%02dT00:00:00Z', 10 + $index));
        }

        // The newest-first order the SELECT produces before the shuffle: the
        // most recent date ('entry-8') first, down to 'entry-1'.
        $newestFirst = array_map(
            static fn (int $index) => 'entry-' . $index,
            range(8, 1),
        );

        $shuffled = array_map(
            static fn ($line) => $line->title,
            $this->loader()->load($this->userId(), $this->poolRequest(orderSeed: 4242)),
        );

        // Same multiset, different order — the shuffle actually happens.
        self::assertEqualsCanonicalizing($newestFirst, $shuffled);
        self::assertNotSame($newestFirst, $shuffled);
    }

    public function testTheShufflePreservesTheMultisetWithoutLossOrDuplication(): void
    {
        $expected = [];
        foreach (range(1, 8) as $index) {
            $entry = $this->entry('entry-' . $index, sprintf('2026-07-%02dT00:00:00Z', 10 + $index));
            $expected[] = $entry->getId();
        }

        $ids = array_map(
            static fn ($line) => $line->entryId,
            $this->loader()->load($this->userId(), $this->poolRequest(orderSeed: 4242)),
        );

        self::assertCount(\count($expected), $ids);
        self::assertEqualsCanonicalizing($expected, $ids);
    }

    public function testAnEmptyPoolPassesThroughUnchanged(): void
    {
        self::assertSame([], $this->loader()->load($this->userId(), $this->poolRequest(orderSeed: 4242)));
    }

    public function testASingleItemPoolPassesThroughUnchanged(): void
    {
        $only = $this->entry('only', '2026-07-10T00:00:00Z');

        $lines = $this->loader()->load($this->userId(), $this->poolRequest(orderSeed: 4242));

        self::assertSame([$only->getId()], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testLinesForIdsDropsPrunedIds(): void
    {
        $entry = $this->entry('kept', '2026-07-10T00:00:00Z');
        $keptId = $entry->getId();
        self::assertNotNull($keptId);

        $linesById = $this->loader()->linesForIds($this->userId(), [$keptId, 999999]);

        self::assertSame([$keptId], array_keys($linesById));
        self::assertSame('kept', $linesById[$keptId]->title);
    }

    public function testLinesForIdsCarryTheirSharedArticle(): void
    {
        $socialFeed = new Feed('https://bsky.app/profile/alice.bsky.social/rss');
        $this->entityManager->persist($socialFeed);
        $this->entityManager->persist(
            new Subscription($this->user, $socialFeed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );
        $this->entityManager->flush();
        $post = $this->entryIn($socialFeed, 'post', '2026-07-10T00:00:00Z');
        $content = new LinkCardContent('https://news.example.com/story', 'Story', null, null, 'Example');
        $cards = self::getContainer()->get(LinkCardRepository::class);
        self::assertInstanceOf(LinkCardRepository::class, $cards);
        $cards->append($post, [SharedLinks::of($this->entityManager, $content)]);
        $this->entityManager->flush();

        $linesById = $this->loader()->linesForIds($this->userId(), [$post->requireId()]);

        self::assertSame('Story', $linesById[$post->requireId()]->sharedArticle?->title);
    }

    public function testLinesForIdsWithAnEmptyIdListReturnsNothing(): void
    {
        $this->entry('unused', '2026-07-10T00:00:00Z');

        self::assertSame([], $this->loader()->linesForIds($this->userId(), []));
    }

    /**
     * Counts queries: a result-only assertion cannot tell the early return from an `IN ()` query that found nothing,
     * and a hand-built `IN ()` is a SQL syntax error.
     */
    public function testLinesForIdsWithAnEmptyIdListNeverQueriesTheDatabase(): void
    {
        $this->entry('unused', '2026-07-10T00:00:00Z');

        /** @var QueryRecorder $recorder */
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        $recorder->reset();

        $this->loader()->linesForIds($this->userId(), []);

        self::assertSame([], $recorder->queries());
    }

    public function testLinesForIdsResolvesMultipleEntries(): void
    {
        $first = $this->entry('first', '2026-07-10T00:00:00Z');
        $second = $this->entry('second', '2026-07-11T00:00:00Z');
        $firstId = $first->getId();
        $secondId = $second->getId();
        self::assertNotNull($firstId);
        self::assertNotNull($secondId);

        $linesById = $this->loader()->linesForIds($this->userId(), [$firstId, $secondId]);

        // linesForIds() returns a map keyed by entry id, not an ordered list
        // (callers that need snapshot order re-derive it themselves via
        // linesInSnapshotOrder()), so only set membership is a contract here.
        self::assertEqualsCanonicalizing([$firstId, $secondId], array_keys($linesById));
    }

    public function testLinesForIdsCarriesTheSubscriptionsCustomTitle(): void
    {
        $this->subscription->setCustomTitle('My Custom Feed');
        $this->entityManager->flush();

        $entry = $this->entry('titled', '2026-07-10T00:00:00Z');
        $entryId = $entry->getId();
        self::assertNotNull($entryId);

        $linesById = $this->loader()->linesForIds($this->userId(), [$entryId]);

        self::assertSame('My Custom Feed', $linesById[$entryId]->feedName);
    }

    public function testFeedNamePrefersTheSubscriptionsCustomTitle(): void
    {
        $this->subscription->setCustomTitle('My Custom Feed');
        $this->entityManager->flush();
        $this->entry('titled', '2026-07-10T00:00:00Z');

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame('My Custom Feed', $lines[0]->feedName);
    }

    public function testDescriptionPrefersTheSummaryOverTheContentHtml(): void
    {
        $entry = $this->entry('described', '2026-07-10T00:00:00Z');
        $entry->recordText($entry->getText()->withSummary('Summary text'));
        $entry->recordText($entry->getText()->withContentHtml('<p>Content text</p>'));
        $this->entityManager->flush();

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame('Summary text', $lines[0]->description);
    }

    public function testFeedNameFallsBackToTheFeedTitleWithoutACustomTitle(): void
    {
        $this->entry('untitled', '2026-07-10T00:00:00Z');

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame('Example', $lines[0]->feedName);
    }

    public function testSummarizeReportsTheTotalAndTheDateSpan(): void
    {
        $oldest = $this->entry('oldest', '2026-07-10T00:00:00Z');
        $this->entry('middle', '2026-07-15T00:00:00Z');
        $newest = $this->entry('newest', '2026-07-20T00:00:00Z');

        $ids = [$oldest->requireId(), $newest->requireId()];
        // Only two of the three ids are passed, so the span and count reflect
        // exactly the set handed in, not the whole feed.
        $summary = $this->loader()->summarize($this->userId(), $ids);

        self::assertNotNull($summary);
        self::assertSame(2, $summary->total);
        self::assertSame('2026-07-10', $summary->oldest);
        self::assertSame('2026-07-20', $summary->newest);
    }

    public function testSummarizeReturnsNullForAnEmptyIdList(): void
    {
        $this->entry('unused', '2026-07-10T00:00:00Z');

        self::assertNull($this->loader()->summarize($this->userId(), []));
    }

    public function testSummarizeReturnsNullWhenEveryIdIsPruned(): void
    {
        $this->entry('present', '2026-07-10T00:00:00Z');

        // Ids that resolve to no present entry aggregate to a zero count with
        // null MIN/MAX, which the loader reports as no summary at all.
        self::assertNull($this->loader()->summarize($this->userId(), [999999, 1000000]));
    }

    public function testSummarizeExcludesAnEntryInAnUnsubscribedFeed(): void
    {
        $subscribed = $this->entry('subscribed', '2026-07-10T00:00:00Z');

        $otherFeed = new Feed('https://example.com/other.xml');
        $otherFeed->setTitle('Other');
        $this->entityManager->persist($otherFeed);
        $foreignPublishedAt = new \DateTimeImmutable('2026-08-01T00:00:00Z');
        $foreign = new Entry(
            $otherFeed,
            'foreign',
            'https://example.com/foreign',
            'foreign',
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            $foreignPublishedAt,
        );
        $foreign->setPublishedAt($foreignPublishedAt);
        $this->entityManager->persist($foreign);
        $this->entityManager->flush();

        $summary = $this->loader()->summarize(
            $this->userId(),
            [$subscribed->requireId(), $foreign->requireId()],
        );

        // The unsubscribed entry is the newest, so if the subscription gate
        // leaked it the newest date would be 2026-08-01 and the count 2.
        self::assertNotNull($summary);
        self::assertSame(1, $summary->total);
        self::assertSame('2026-07-10', $summary->oldest);
        self::assertSame('2026-07-10', $summary->newest);
    }

    public function testSummarizeWithAnEmptyIdListNeverQueriesTheDatabase(): void
    {
        $this->entry('unused', '2026-07-10T00:00:00Z');

        /** @var QueryRecorder $recorder */
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        $recorder->reset();

        $this->loader()->summarize($this->userId(), []);

        self::assertSame([], $recorder->queries());
    }

    public function testAFeedExcludedFromForYouContributesNoCandidates(): void
    {
        $excludedFeed = new Feed('https://example.com/excluded-feed.xml');
        $excludedFeed->setTitle('Excluded');
        $this->entityManager->persist($excludedFeed);

        $excludedSubscription = new Subscription(
            $this->user,
            $excludedFeed,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
        );
        $excludedSubscription->changeInclusions(new InclusionChange(forYou: false));
        $this->entityManager->persist($excludedSubscription);
        $this->entityManager->flush();

        $included = $this->entry('included', '2026-07-10T00:00:00Z');
        $excludedEntry = $this->entryIn($excludedFeed, 'excluded', '2026-07-10T00:00:00Z');

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        self::assertSame([$included->getId()], array_map(static fn ($line) => $line->entryId, $lines));

        $linesById = $this->loader()->linesForIds(
            $this->userId(),
            [$included->requireId(), $excludedEntry->requireId()],
        );

        self::assertSame([$included->getId()], array_keys($linesById));

        $summary = $this->loader()->summarize(
            $this->userId(),
            [$included->requireId(), $excludedEntry->requireId()],
        );

        self::assertNotNull($summary);
        self::assertSame(1, $summary->total);
    }

    public function testAnEntryOlderThanTheWindowIsExcluded(): void
    {
        $this->entry('too-old', '2026-07-09T23:59:59Z');
        $inside = $this->entry('inside', '2026-07-11T00:00:00Z');

        $lines = $this->loader()->load(
            $this->userId(),
            $this->poolRequest(since: '2026-07-10T00:00:00Z'),
        );

        self::assertSame([$inside->getId()], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testAnEntryExactlyOnTheWindowBoundaryIsIncluded(): void
    {
        $onBoundary = $this->entry('on-boundary', '2026-07-10T00:00:00Z');

        $lines = $this->loader()->load(
            $this->userId(),
            $this->poolRequest(since: '2026-07-10T00:00:00Z'),
        );

        // `>=`, not `>`: the boundary instant belongs to the window.
        self::assertSame([$onBoundary->getId()], array_map(static fn ($line) => $line->entryId, $lines));
    }

    public function testCrossFeedDuplicateIsOfferedOnce(): void
    {
        $secondFeed = new Feed('https://example.com/second-feed.xml');
        $secondFeed->setTitle('Second');
        $this->entityManager->persist($secondFeed);
        $secondSubscription = new Subscription(
            $this->user,
            $secondFeed,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
        );
        $this->entityManager->persist($secondSubscription);
        $this->entityManager->flush();

        $lower = $this->duplicateEntry($this->feed, 'lower-copy', 'urlhash-shared', '2026-07-10T09:00:00Z');
        $higher = $this->duplicateEntry($secondFeed, 'higher-copy', 'urlhash-shared', '2026-07-10T10:00:00Z');

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        $ids = array_map(static fn ($line) => $line->entryId, $lines);
        self::assertContains($lower->getId(), $ids);
        self::assertNotContains($higher->getId(), $ids);
        self::assertSame(1, \count(array_filter($ids, static fn ($id) => $id === $lower->getId())));
    }

    public function testDuplicateWhoseLowerCopyIsOutOfScopeDoesNotHideTheHigherCopy(): void
    {
        $secondFeed = new Feed('https://example.com/second-feed.xml');
        $secondFeed->setTitle('Second');
        $this->entityManager->persist($secondFeed);
        $secondSubscription = new Subscription(
            $this->user,
            $secondFeed,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
        );
        $this->entityManager->persist($secondSubscription);
        $this->entityManager->flush();

        $lower = $this->duplicateEntry($this->feed, 'lower-copy', 'urlhash-out-of-scope', '2026-07-10T09:00:00Z');
        $higher = $this->duplicateEntry($secondFeed, 'higher-copy', 'urlhash-out-of-scope', '2026-07-10T10:00:00Z');

        // The viewed lower-id copy fails poolScope's not-interacted clause. Without that clause in the collapse
        // semi-join it would still block the higher copy and leave a hole in the pool.
        $state = new EntryState($this->user, $lower);
        $state->markViewed(new \DateTimeImmutable('2026-07-10T09:30:00Z'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $lines = $this->loader()->load($this->userId(), $this->poolRequest());

        $ids = array_map(static fn ($line) => $line->entryId, $lines);
        self::assertContains($higher->getId(), $ids);
        self::assertNotContains($lower->getId(), $ids);
    }

    public function testThePoolSizeStillCapsTheCandidatesInsideTheWindow(): void
    {
        $this->entry('older-inside', '2026-07-11T00:00:00Z');
        $this->entry('newer-inside', '2026-07-12T00:00:00Z');
        $this->entry('outside', '2026-07-09T00:00:00Z');

        $lines = $this->loader()->load(
            $this->userId(),
            $this->poolRequest(poolSize: 1, since: '2026-07-10T00:00:00Z'),
        );

        // The cap selects the newest inside the window, never reaching past it.
        self::assertSame(['newer-inside'], array_map(static fn ($line) => $line->title, $lines));
    }

    private function poolRequest(
        int $poolSize = 100,
        int $orderSeed = 1,
        string $since = '2000-01-01T00:00:00Z',
    ): CandidatePoolRequestModel {
        return new CandidatePoolRequestModel(
            since: new \DateTimeImmutable($since),
            poolSize: $poolSize,
            orderSeed: $orderSeed,
        );
    }

    private function answering(Entry $reply, string $parent): void
    {
        $reply->setDiscussion($reply->getDiscussion()->withReplyParent($parent));
    }

    private function entry(string $guid, string $published): Entry
    {
        return $this->entryIn($this->feed, $guid, $published);
    }

    private function entryIn(Feed $feed, string $guid, string $published): Entry
    {
        $publishedAt = new \DateTimeImmutable($published);
        $entry = new Entry(
            $feed,
            $guid,
            'https://example.com/' . $guid,
            $guid,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            $publishedAt,
        );
        $entry->setPublishedAt($publishedAt);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function duplicateEntry(Feed $feed, string $guid, string $urlHash, string $published): Entry
    {
        $publishedAt = new \DateTimeImmutable($published);
        $entry = new Entry(
            $feed,
            $guid,
            'https://example.com/shared-article',
            $guid,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            $publishedAt,
            $urlHash,
        );
        $entry->setPublishedAt($publishedAt);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function linkNewItem(Entry $entry, CanonicalItemKind $kind): CanonicalItem
    {
        return LikedPostFixtures::linkNewItem($this->entityManager, $entry, $kind, 'item-' . $entry->requireId());
    }

    private function likeAs(User $reader, Entry $entry): void
    {
        LikedPostFixtures::persistLike(
            $this->entityManager,
            $reader,
            $this->linkNewItem($entry, CanonicalItemKind::Mastodon),
            new \DateTimeImmutable('2026-07-11T00:00:00Z'),
        );
        $this->entityManager->flush();
    }

    private function voteOn(Entry $entry, VoteScore $score): void
    {
        LikedPostFixtures::persistVote(
            $this->entityManager,
            $this->user,
            $this->linkNewItem($entry, CanonicalItemKind::Lemmy),
            $score,
            new \DateTimeImmutable('2026-07-11T00:00:00Z'),
        );
        $this->entityManager->flush();
    }

    private function userId(): int
    {
        return $this->user->requireId();
    }

    private function loader(): RecommendationCandidateLoader
    {
        /** @var RecommendationCandidateLoader $loader */
        $loader = self::getContainer()->get(RecommendationCandidateLoader::class);

        return $loader;
    }
}
