<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh\Pass;

use App\Entity\Feed;
use App\Service\Ingestion\Refresh\Model\FeedOutcome;
use App\Service\Ingestion\Refresh\Model\FeedRefreshResultModel;
use App\Service\Ingestion\Refresh\Pass\FeedClaims;
use App\Service\Ingestion\Refresh\Pass\RefreshPass;
use App\Tests\DbTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class RefreshPassTest extends DbTestCase
{
    /** Below BudgetedFeedQueue's 10-second margin: only the first feed ever starts. */
    private const int ONE_FEED_BUDGET = 5;

    private const int WHOLE_BATCH_BUDGET = 300;

    private MockClock $clock;
    private InMemoryStore $lockStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-07-21 12:00:00', 'UTC');
        $this->lockStore = new InMemoryStore();
    }

    public function testFindsEachFeedByItsId(): void
    {
        [$one, $two] = $this->feeds(2);
        $pass = $this->pass([$one, $two], self::WHOLE_BATCH_BUDGET);

        self::assertSame($two, $pass->feed($two->requireId()));
        self::assertSame($one, $pass->feed($one->requireId()));
    }

    public function testStartedFeedIdsAreTheOnesTheBudgetLetThrough(): void
    {
        [$one, $two] = $this->feeds(2);
        $pass = $this->pass([$one, $two], self::ONE_FEED_BUDGET);

        self::assertCount(1, iterator_to_array($pass->startedFeeds()));
        self::assertSame([$one->requireId()], $pass->startedFeedIds());
    }

    public function testAFeedAnotherPassHoldsIsNotStarted(): void
    {
        [$free, $held] = $this->feeds(2);
        $otherPass = $this->otherPassClaims();
        $otherPass->claim($held->requireId());
        $pass = $this->pass([$free, $held], self::WHOLE_BATCH_BUDGET);

        self::assertSame([$free->requireId()], array_keys(iterator_to_array($pass->startedFeeds())));
        self::assertSame([$held->requireId()], $pass->heldFeedIds());
    }

    public function testAHeldFeedDoesNotCountAsStartedAgainstTheBudget(): void
    {
        [$held, $free] = $this->feeds(2);
        $otherPass = $this->otherPassClaims();
        $otherPass->claim($held->requireId());
        $pass = $this->pass([$held, $free], self::ONE_FEED_BUDGET);

        self::assertSame([$free->requireId()], array_keys(iterator_to_array($pass->startedFeeds())));
    }

    public function testAFeedTheBudgetNeverStartsIsNeverClaimed(): void
    {
        [$one, $two] = $this->feeds(2);
        $pass = $this->pass([$one, $two], self::ONE_FEED_BUDGET);

        self::assertSame([$one->requireId()], array_keys(iterator_to_array($pass->startedFeeds())));
        self::assertTrue($this->otherPassClaims()->claim($two->requireId()));
    }

    public function testAnAbortDuringOutcomesLeavesEveryUnprocessedFeedRemaining(): void
    {
        $feeds = $this->feeds(15);
        $pass = $this->pass($feeds, self::WHOLE_BATCH_BUDGET);
        iterator_to_array($pass->startedFeeds());
        // Every count gets a distinct value, so a swapped argument in RefreshPass::aborted() fails this test.
        $pass->tally->record(FeedRefreshResultModel::fetched(1), $feeds[0]);
        $pass->tally->record(FeedRefreshResultModel::fetched(1), $feeds[1]);
        $pass->tally->record(FeedRefreshResultModel::fetched(1), $feeds[2]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::NotModified), $feeds[3]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::NotModified), $feeds[4]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Throttled), $feeds[5]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Failed), $feeds[6]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Failed), $feeds[7]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Failed), $feeds[8]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Aborted), $feeds[9]);

        $report = $pass->abortedDuringOutcomes();

        self::assertSame('aborted', $report->status);
        self::assertSame(15, $report->total);
        self::assertSame(3, $report->fetched);
        self::assertSame(2, $report->notModified);
        self::assertSame(4, $report->failed);
        self::assertSame(1, $report->throttled);
        self::assertSame(0, $report->skippedForBudget);
        self::assertSame(5, $report->remaining);
        self::assertSame(0, $report->pruned);
    }

    public function testAnAbortAfterOutcomesLeavesTheFeedsTheBudgetNeverStartedRemaining(): void
    {
        [$one, $two, $three] = $this->feeds(3);
        $pass = $this->pass([$one, $two, $three], self::ONE_FEED_BUDGET);
        iterator_to_array($pass->startedFeeds());
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Throttled), $one);

        $report = $pass->abortedAfterOutcomes();

        self::assertSame('aborted', $report->status);
        self::assertSame(3, $report->total);
        self::assertSame(0, $report->fetched);
        self::assertSame(0, $report->notModified);
        self::assertSame(0, $report->failed);
        self::assertSame(1, $report->throttled);
        self::assertSame(0, $report->skippedForBudget);
        self::assertSame(2, $report->remaining);
        self::assertSame(0, $report->pruned);
    }

    public function testTheTwoAbortsCountRemainingDifferentlyWhenAStartedFeedWasNeverRecorded(): void
    {
        [$one, $two, $three] = $this->feeds(3);
        $pass = $this->pass([$one, $two, $three], self::ONE_FEED_BUDGET);
        iterator_to_array($pass->startedFeeds());

        self::assertSame(3, $pass->abortedDuringOutcomes()->remaining);
        self::assertSame(2, $pass->abortedAfterOutcomes()->remaining);
    }

    public function testAFinishedPassCarriesTheTallyTheBudgetSkipsAndTheCallersCounts(): void
    {
        $feeds = $this->feeds(6);
        $pass = $this->pass($feeds, self::ONE_FEED_BUDGET);
        iterator_to_array($pass->startedFeeds());
        // Every count gets a distinct value, so a swapped argument in RefreshPass::finished() fails this test.
        $pass->tally->record(FeedRefreshResultModel::fetched(1), $feeds[0]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::NotModified), $feeds[1]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::NotModified), $feeds[2]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Failed), $feeds[3]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Failed), $feeds[3]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Failed), $feeds[3]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Throttled), $feeds[4]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Throttled), $feeds[4]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Throttled), $feeds[4]);
        $pass->tally->record(FeedRefreshResultModel::fromOutcome(FeedOutcome::Throttled), $feeds[5]);

        $report = $pass->finished(7, 8);

        self::assertSame('partial', $report->status);
        self::assertSame(6, $report->total);
        self::assertSame(1, $report->fetched);
        self::assertSame(2, $report->notModified);
        self::assertSame(3, $report->failed);
        self::assertSame(4, $report->throttled);
        self::assertSame(5, $report->skippedForBudget);
        self::assertSame(7, $report->remaining);
        self::assertSame(8, $report->pruned);
    }

    /**
     * @return list<Feed>
     */
    private function feeds(int $count): array
    {
        $feeds = [];
        for ($index = 1; $index <= $count; ++$index) {
            $feed = new Feed(sprintf('https://feed%d.example.com/rss', $index));
            $this->entityManager->persist($feed);
            $feeds[] = $feed;
        }
        $this->entityManager->flush();

        return $feeds;
    }

    /**
     * @param list<Feed> $feeds
     */
    private function pass(array $feeds, int $budgetSeconds): RefreshPass
    {
        return new RefreshPass(
            $feeds,
            $this->clock,
            $this->clock->now()->getTimestamp() + $budgetSeconds,
            new FeedClaims(new LockFactory($this->lockStore)),
            honoursHostWaits: false,
        );
    }

    private function otherPassClaims(): FeedClaims
    {
        return new FeedClaims(new LockFactory($this->lockStore));
    }
}
