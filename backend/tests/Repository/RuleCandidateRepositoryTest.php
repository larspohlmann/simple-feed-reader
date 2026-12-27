<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Enum\SocialNetwork;
use App\Repository\DatabasePlatform;
use App\Repository\RuleCandidateRepository;
use App\Service\Library\Rule\Model\MatchableEntryModel;
use App\Service\Library\Rule\Model\RuleSliceModel;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;

final class RuleCandidateRepositoryTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private RuleCandidateRepository $candidates;

    protected function setUp(): void
    {
        parent::setUp();

        $this->candidates = new RuleCandidateRepository($this->entityManager);
    }

    public function testTheNewestEntryIdIsZeroWithoutEntries(): void
    {
        self::assertSame(0, $this->candidates->findNewestEntryId());
    }

    public function testTheNewestEntryIdIsTheHighestId(): void
    {
        $feed = $this->persistFeed('https://example.com/a.xml');
        $this->persistEntry($feed, 'older');
        $newest = $this->persistEntry($feed, 'newest');

        self::assertSame($newest->requireId(), $this->candidates->findNewestEntryId());
    }

    public function testTheSpanEndIsTheIdOfTheLastEntryOfTheSpan(): void
    {
        $feed = $this->persistFeed('https://example.com/a.xml');
        $first = $this->persistEntry($feed, 'one');
        $second = $this->persistEntry($feed, 'two');
        $third = $this->persistEntry($feed, 'three');

        self::assertSame($second->requireId(), $this->candidates->findSpanEndEntryId(0, 2));
        self::assertSame($third->requireId(), $this->candidates->findSpanEndEntryId($first->requireId(), 2));
    }

    public function testASpanWithFewerEntriesLeftHasNoEnd(): void
    {
        $feed = $this->persistFeed('https://example.com/a.xml');
        $this->persistEntry($feed, 'one');
        $second = $this->persistEntry($feed, 'two');

        self::assertNull($this->candidates->findSpanEndEntryId(0, 3));
        self::assertNull($this->candidates->findSpanEndEntryId($second->requireId(), 1));
    }

    public function testEntriesPassedAreCountedUpToThePositionAndUpToTheCeiling(): void
    {
        $feed = $this->persistFeed('https://example.com/a.xml');
        $first = $this->persistEntry($feed, 'one');
        $this->persistEntry($feed, 'two');
        $third = $this->persistEntry($feed, 'three');
        $this->persistEntry($feed, 'above the ceiling');

        self::assertSame(
            ['passed' => 1, 'total' => 3],
            $this->candidates->countEntriesPassed($first->requireId(), $third->requireId()),
        );
        self::assertSame(['passed' => 0, 'total' => 3], $this->candidates->countEntriesPassed(0, $third->requireId()));
        self::assertSame(['passed' => 0, 'total' => 0], $this->candidates->countEntriesPassed(0, 0));
    }

    public function testTheEntriesPassedCountCarriesTheFeedRootHint(): void
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $this->candidates->countEntriesPassed(0, 1);

        self::assertCount(1, $recorder->queriesMatching('idx_entry_feed_root) */'));
    }

    public function testSqliteCountsEntriesPassedOffACoveringIndex(): void
    {
        if (DatabasePlatform::isMySql($this->entityManager->getConnection())) {
            self::markTestSkipped('EXPLAIN QUERY PLAN is SQLite only.');
        }
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $this->candidates->countEntriesPassed(0, 1);

        $statements = $recorder->queriesMatching('FROM entry ');
        self::assertCount(1, $statements);
        $plan = $this->entityManager->getConnection()->fetchAssociative('EXPLAIN QUERY PLAN ' . $statements[0]);
        self::assertIsArray($plan);
        self::assertIsString($plan['detail']);
        self::assertStringStartsWith('SCAN e0_ USING COVERING INDEX', $plan['detail']);
    }

    public function testTheSpanEndIsReadOffThePrimaryKey(): void
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $this->candidates->findSpanEndEntryId(0, 2);

        self::assertCount(1, $recorder->queriesMatching('PRIMARY) */'));
    }

    public function testMutingSubscribersAreKeyedByFeedAndLeaveOutSubscribersWithoutRules(): void
    {
        $first = $this->persistFeed('https://example.com/a.xml');
        $second = $this->persistFeed('https://example.com/b.xml');
        $unasked = $this->persistFeed('https://example.com/c.xml');
        $alice = $this->subscribe($this->user('alice@example.com'), $first, $second, $unasked);
        $carol = $this->subscribe($this->user('carol@example.com'), $first);
        $this->subscribe($this->user('bob@example.com'), $first, $second);
        $this->persistRule($alice, RuleConditionKind::Words, 'one');
        $this->persistRule($alice, RuleConditionKind::Words, 'two');
        $this->persistRule($carol, RuleConditionKind::Words, 'one');

        $subscriberIds = $this->candidates->findSubscriberIdsWithRulesByFeedIds(
            [$first->requireId(), $second->requireId()],
        );

        self::assertEqualsCanonicalizing(
            [$alice->requireId(), $carol->requireId()],
            $subscriberIds[$first->requireId()],
        );
        self::assertEqualsCanonicalizing([$first->requireId(), $second->requireId()], array_keys($subscriberIds));
        self::assertSame([$alice->requireId()], $subscriberIds[$second->requireId()]);
    }

    public function testNoFeedAsksNothing(): void
    {
        self::assertSame([], $this->candidates->findSubscriberIdsWithRulesByFeedIds([]));
    }

    public function testMatchableEntriesCarryWhatTheMatcherReads(): void
    {
        $feed = $this->persistFeed(NetworkFeedSubscriptions::MASTODON_PROFILE);
        $post = $this->persistEntry($feed, 'A post', 'https://mastodon.social/@Gargron');
        $post->recordText($post->getText()->withSummary('The summary'));
        $this->entityManager->flush();

        $matchable = $this->candidates->findMatchableEntries([$post->requireId()]);

        self::assertEquals(
            [new MatchableEntryModel(
                $post->requireId(),
                $feed->requireId(),
                'A post',
                'The summary',
                SocialNetwork::Mastodon,
                'https://mastodon.social/@Gargron',
            )],
            $matchable,
        );
    }

    public function testNoEntryIdAsksNothing(): void
    {
        self::assertSame([], $this->candidates->findMatchableEntries([]));
    }

    public function testFeedEntriesAfterAreTheFeedsOwnPastTheKeyLowestFirst(): void
    {
        $feed = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $skipped = $this->persistEntry($feed, 'Skipped');
        $this->persistEntry($other, 'Elsewhere');
        $first = $this->persistEntry($feed, 'First');
        $second = $this->persistEntry($feed, 'Second');
        $this->persistEntry($feed, 'Past the limit');

        $entries = $this->candidates->findFeedEntriesAfter($feed->requireId(), $skipped->requireId(), 2);

        self::assertSame(
            [$first->requireId(), $second->requireId()],
            array_map(static fn (MatchableEntryModel $entry): int => $entry->entryId, $entries),
        );
    }

    public function testACategorySlicePrefiltersOnTheLabels(): void
    {
        $feed = $this->persistFeed();
        $user = $this->subscribe($this->user('alice@example.com'), $feed);
        $tagged = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($tagged, 'Sponsored content');
        $this->persistEntry($feed, 'Sponsored');

        $entries = $this->candidates->findCandidates(new RuleSliceModel(
            $user->requireId(),
            RuleConditionKind::Category,
            'sponsor',
            0,
            $tagged->requireId() + 1,
            null,
        ), 10);

        self::assertSame(
            [$tagged->requireId()],
            array_map(static fn (MatchableEntryModel $entry): int => $entry->entryId, $entries),
        );
    }

    public function testARestrictedSliceReadsOnlyItsFeeds(): void
    {
        $chosen = $this->persistFeed('https://example.com/a.xml');
        $other = $this->persistFeed('https://example.com/b.xml');
        $user = $this->subscribe($this->user('alice@example.com'), $chosen, $other);
        $inChosen = $this->persistEntry($chosen, 'Hello');
        $last = $this->persistEntry($other, 'Hello');

        $entries = $this->candidates->findCandidates(new RuleSliceModel(
            $user->requireId(),
            RuleConditionKind::Words,
            null,
            0,
            $last->requireId(),
            [$chosen->requireId()],
        ), 10);

        self::assertSame(
            [$inChosen->requireId()],
            array_map(static fn (MatchableEntryModel $entry): int => $entry->entryId, $entries),
        );
    }

    public function testCandidatesAreTheLowestIdsAcrossTheFeedsUpToTheLimit(): void
    {
        $first = $this->persistFeed('https://example.com/a.xml');
        $second = $this->persistFeed('https://example.com/b.xml');
        $user = $this->subscribe($this->user('alice@example.com'), $first, $second);
        $oldest = $this->persistEntry($second, 'Hello');
        $next = $this->persistEntry($first, 'Hello');
        $last = $this->persistEntry($second, 'Hello');

        $entries = $this->candidates->findCandidates(new RuleSliceModel(
            $user->requireId(),
            RuleConditionKind::Words,
            null,
            0,
            $last->requireId(),
            [$first->requireId(), $second->requireId()],
        ), 2);

        self::assertSame(
            [$oldest->requireId(), $next->requireId()],
            array_map(static fn (MatchableEntryModel $entry): int => $entry->entryId, $entries),
        );
    }

    public function testASliceWithNoFeedAsksNothing(): void
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        self::assertSame([], $this->candidates->findCandidates(
            new RuleSliceModel(1, RuleConditionKind::Words, null, 0, 10, []),
            10,
        ));
        self::assertSame([], $recorder->queries());
    }

    private function subscribe(User $user, Feed ...$feeds): User
    {
        foreach ($feeds as $feed) {
            $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01')));
        }
        $this->entityManager->flush();

        return $user;
    }
}
