<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh\Pass;

use App\Entity\Feed;
use App\Service\Ingestion\Refresh\FeedOutcomePersister;
use App\Service\Ingestion\Refresh\Model\FeedOutcome;
use App\Service\Ingestion\Refresh\Model\FeedRefreshResultModel;
use App\Service\Outbound\Fetch\Model\FetchOutcomeModel;
use App\Service\Social\Social\Model\TimelineOutcome\AccountPausedTimelineModel;
use App\Service\Social\Social\Model\TimelineOutcome\AccountThrottledTimelineModel;
use App\Service\Social\Social\Model\TimelineOutcome\FailedTimelineModel;
use App\Service\Social\Social\Model\TimelineOutcome\FetchedTimelineModel;
use App\Service\Social\Social\Model\TimelineOutcome\ThrottledTimelineModel;
use App\Service\Social\Social\Model\TimelineOutcome\TimelineOutcomeModelInterface;

/** Stores one refresh's outcomes as they land, each as of the moment the refresh started. */
final readonly class PassOutcomeStore
{
    public function __construct(private FeedOutcomePersister $outcomePersister, private \DateTimeImmutable $now)
    {
    }

    /** @throws \DateMalformedStringException */
    public function storeFetched(Feed $feed, FetchOutcomeModel $outcome): FeedRefreshResultModel
    {
        return $this->outcomePersister->persist($feed, $outcome, $this->now);
    }

    /** @throws \DateMalformedStringException */
    public function storeHostWait(Feed $feed): FeedRefreshResultModel
    {
        return $this->outcomePersister->storeHostWait($feed);
    }

    /** @throws \DateMalformedStringException */
    public function storeTimeline(Feed $feed, TimelineOutcomeModelInterface $outcome): FeedRefreshResultModel
    {
        return match (true) {
            $outcome instanceof FetchedTimelineModel => $this->outcomePersister->storeTimeline(
                $feed,
                $outcome->page,
                $this->now,
            ),
            $outcome instanceof ThrottledTimelineModel => $this->outcomePersister->storeThrottled(
                $feed,
                $outcome->retryAfterSeconds,
            ),
            $outcome instanceof FailedTimelineModel => $this->outcomePersister->storeFailure($feed, $outcome->failure),
            // Held back this refresh: the feed keeps its schedule for the next one.
            $outcome instanceof AccountThrottledTimelineModel => FeedRefreshResultModel::fromOutcome(
                FeedOutcome::Throttled,
            ),
            $outcome instanceof AccountPausedTimelineModel => FeedRefreshResultModel::fromOutcome(FeedOutcome::Failed),
        };
    }
}
