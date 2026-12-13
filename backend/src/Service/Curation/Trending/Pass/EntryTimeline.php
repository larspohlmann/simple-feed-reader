<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Pass;

/** One run's times: when each entry was published, and when it arrived for this build (created or re-analysed). */
final class EntryTimeline
{
    /** @var array<int, int> entry id => effective date in Unix seconds */
    private array $effectiveTimes = [];

    /** @var array<int, int> entry id => arrival in Unix seconds */
    private array $arrivals = [];

    public function __construct(private readonly int $maxLinkGapSeconds)
    {
    }

    public function add(int $entryId, \DateTimeImmutable $effectiveDate, \DateTimeImmutable $arrivedAt): void
    {
        $this->effectiveTimes[$entryId] = $effectiveDate->getTimestamp();
        $this->arrivals[$entryId] = $arrivedAt->getTimestamp();
    }

    public function readEffectiveTime(int $entryId): int
    {
        return $this->effectiveTimes[$entryId];
    }

    public function gapSeconds(int $oneEntryId, int $otherEntryId): int
    {
        return abs($this->effectiveTimes[$oneEntryId] - $this->effectiveTimes[$otherEntryId]);
    }

    public function withinGap(int $oneEntryId, int $otherEntryId): bool
    {
        return $this->gapSeconds($oneEntryId, $otherEntryId) <= $this->maxLinkGapSeconds;
    }

    /** @return list<int> ascending */
    public function collectArrivedAfter(\DateTimeImmutable $after): array
    {
        $arrived = array_keys(array_filter(
            $this->arrivals,
            static fn (int $arrival): bool => $arrival > $after->getTimestamp(),
        ));
        sort($arrived);

        return $arrived;
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<int> the newest by effective time, ties to the higher id
     */
    public function pickNewest(array $entryIds, int $count): array
    {
        return \array_slice($this->sortNewestFirst($entryIds), 0, $count);
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<int> by effective time, newest first, ties to the higher id
     */
    public function sortNewestFirst(array $entryIds): array
    {
        usort(
            $entryIds,
            fn (int $left, int $right): int => [$this->effectiveTimes[$right], $right]
                <=> [$this->effectiveTimes[$left], $left],
        );

        return $entryIds;
    }
}
