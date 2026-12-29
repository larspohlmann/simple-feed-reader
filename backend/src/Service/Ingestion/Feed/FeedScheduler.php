<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Feed;

use App\Entity\Feed;
use App\Enum\SocialFeedKind;
use App\Service\Ingestion\Feed\Model\PollPaceModel;
use App\Service\Ingestion\Feed\Model\PublisherWaitModel;
use App\Service\Ingestion\Feed\PrivateFeedKind\PrivateFeedKindInterface;
use App\Service\Outbound\Fetch\HostThrottle;
use Symfony\Component\Clock\ClockInterface;

final readonly class FeedScheduler
{
    private const int FLOOR_MINUTES = 5;
    private const int SOCIAL_FLOOR_MINUTES = 15;
    private const int CEILING_MINUTES = 120;       // 2 h
    private const int QUIET_CEILING_MINUTES = 360;
    private const int DORMANT_CEILING_MINUTES = 720;
    private const int QUIET_AFTER_DAYS = 3;
    private const int DORMANT_AFTER_DAYS = 7;
    private const int TIMELINE_CEILING_MINUTES = 15;
    private const int FAILURE_CAP_MINUTES = 10080; // 7 days
    private const int FAILURES_UNTIL_GONE = 30;
    private const int MAX_BACKOFF_EXPONENT = 9;
    private const int SECONDS_PER_MINUTE = 60;

    public function __construct(
        private ClockInterface $clock,
        private HostThrottle $hostThrottle,
        private PrivateFeedKindInterface $privateFeedKind,
    ) {
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function recordSuccess(Feed $feed, int $newEntryCount, PublisherWaitModel $wait): void
    {
        // New entries reset to the floor at once, not by halving, or a burst blocks the top of All items (#643).
        $interval = $newEntryCount > 0 ? $this->pickPace($feed)->floorMinutes : $this->grownInterval($feed);

        $now = $this->clock->now();
        $feed->recordSuccessfulFetch($now, max($interval, $wait->ttlMinutes));
        $this->waitUntilStale($feed, $wait);
        if ($newEntryCount > 0) {
            $feed->recordNewEntries($now);
        }
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function recordNotModified(Feed $feed, PublisherWaitModel $wait): void
    {
        $this->recordSuccess($feed, 0, $wait);
    }

    /**
     * A 429 rations, it does not fail: only nextFetchAt moves, or one 429 silences a working feed for hours (#290).
     * lastFetchedAt stays too: the manual refresh's cooldown reads it, and stamping it would block a retry by hand.
     *
     * @throws \DateMalformedStringException
     */
    public function recordThrottled(Feed $feed, ?int $retryAfterSeconds, ?string $answeringUrl = null): void
    {
        $hostWait = $this->hostThrottle->record($answeringUrl ?? $feed->getUrl(), $retryAfterSeconds);
        // A ration can reset in seconds, so without a Retry-After only this feed, not the host, waits out its cadence.
        $wait = $retryAfterSeconds === null ? max($hostWait, $this->cadenceSeconds($feed)) : $hostWait;

        $feed->scheduleNextFetchAt($this->buildInstantAfter($wait));
    }

    /** @throws \DateMalformedStringException */
    public function waitForHost(Feed $feed): void
    {
        $wait = max($this->hostThrottle->remainingSeconds($feed->getUrl()), $this->cadenceSeconds($feed));

        $feed->scheduleNextFetchAt($this->buildInstantAfter($wait));
    }

    /** @throws \DateMalformedStringException */
    private function waitUntilStale(Feed $feed, PublisherWaitModel $wait): void
    {
        $staleAt = $this->buildInstantAfter($wait->freshForSeconds);
        if ($staleAt > $feed->getNextFetchAt()) {
            $feed->scheduleNextFetchAt($staleAt);
        }
    }

    /** @throws \DateMalformedStringException */
    private function buildInstantAfter(int $seconds): \DateTimeImmutable
    {
        return $this->clock->now()->modify(sprintf('+%d seconds', $seconds));
    }

    private function cadenceSeconds(Feed $feed): int
    {
        return $this->cutToOrdinaryCeiling($feed) * self::SECONDS_PER_MINUTE;
    }

    /** Uncut, one timeout or one 429 without a Retry-After silences a quiet feed for half a day or longer. */
    private function cutToOrdinaryCeiling(Feed $feed): int
    {
        return min(self::CEILING_MINUTES, $feed->getFetchIntervalMinutes());
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function recordFailure(Feed $feed, string $message): void
    {
        $failures = $feed->getConsecutiveFailures() + 1;
        $now = $this->clock->now();

        if ($failures >= self::FAILURES_UNTIL_GONE) {
            $feed->markGone($now, $message);

            return;
        }

        $feed->recordFailedFetch($now, $message, $this->backoffMinutes($feed, $failures));
    }

    public function recordGone(Feed $feed, string $message): void
    {
        $feed->markGone($this->clock->now(), $message);
    }

    private function backoffMinutes(Feed $feed, int $failures): int
    {
        $interval = max($this->cutToOrdinaryCeiling($feed), $this->pickPace($feed)->floorMinutes);

        return (int) min(
            self::FAILURE_CAP_MINUTES,
            $interval * (2 ** min($failures, self::MAX_BACKOFF_EXPONENT)),
        );
    }

    /** The grow branch keeps the floor guard: a stored interval <= 0 would otherwise refetch the feed every run. */
    private function grownInterval(Feed $feed): int
    {
        $pace = $this->pickPace($feed);
        $minutes = $feed->getFetchIntervalMinutes();

        return max($pace->floorMinutes, min($pace->ceilingMinutes, $minutes + intdiv($minutes + 1, 2)));
    }

    /** A poll of a private feed costs its account an API call, so only the busiest kinds poll as often as RSS. */
    private function pickPace(Feed $feed): PollPaceModel
    {
        return match ($this->privateFeedKind->findKind($feed)) {
            SocialFeedKind::Home,
            SocialFeedKind::Trending,
            SocialFeedKind::Local,
            SocialFeedKind::All => new PollPaceModel(self::FLOOR_MINUTES, self::TIMELINE_CEILING_MINUTES),
            SocialFeedKind::UserList,
            SocialFeedKind::Author,
            SocialFeedKind::Tag,
            SocialFeedKind::Search => new PollPaceModel(self::SOCIAL_FLOOR_MINUTES, $this->pickQuietCeiling($feed)),
            SocialFeedKind::CustomFeed,
            null => new PollPaceModel(self::FLOOR_MINUTES, $this->pickQuietCeiling($feed)),
        };
    }

    private function pickQuietCeiling(Feed $feed): int
    {
        $lastNewEntryAt = $feed->getLastNewEntryAt();
        if ($lastNewEntryAt === null) {
            return self::CEILING_MINUTES;
        }

        $now = $this->clock->now();

        return match (true) {
            $lastNewEntryAt < $now->modify(sprintf('-%d days', self::DORMANT_AFTER_DAYS))
                => self::DORMANT_CEILING_MINUTES,
            $lastNewEntryAt < $now->modify(sprintf('-%d days', self::QUIET_AFTER_DAYS))
                => self::QUIET_CEILING_MINUTES,
            default => self::CEILING_MINUTES,
        };
    }
}
