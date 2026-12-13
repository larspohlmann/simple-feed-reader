<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\StoryLinkSource;

use App\Service\Curation\Trending\Model\HeadlineOverlapModel;
use App\Service\Curation\Trending\Model\NearMissModel;
use App\Service\Curation\Trending\Model\StoryLinkModel;
use App\Service\Curation\Trending\Pass\TrendingRun;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** Two entries whose headlines overlap enough: about three ordinary stems or two rare ones (#2017). */
#[AsTaggedItem(index: 'headline')]
final readonly class HeadlineLinks implements StoryLinkSourceInterface
{
    private const float MIN_SHARED_WEIGHT = 14.0;
    private const float MIN_SHARE_OF_LIGHTER = 0.3;
    private const int SECONDS_PER_HOUR = 3_600;

    public function links(TrendingRun $run): array
    {
        return $this->linksTouching($run, $run->entryIds());
    }

    /** Each entry's links reach only lower ids, as a headline links to the entries indexed before it. */
    public function linksTouching(TrendingRun $run, array $entryIds): array
    {
        $links = [];
        foreach ($entryIds as $entryId) {
            foreach ($this->overlapsWithEarlier($run, $entryId) as $overlap) {
                if ($run->mayLink($overlap->earlierEntryId, $overlap->entryId) && $this->admits($overlap)) {
                    $links[] = new StoryLinkModel($overlap->earlierEntryId, $overlap->entryId, $overlap->sharedWeight);
                }
            }
        }

        return $links;
    }

    public function admits(HeadlineOverlapModel $overlap): bool
    {
        return $this->weighsEnough($overlap) && $this->sharesEnough($overlap);
    }

    /** @return list<NearMissModel> pairs of different feeds sharing a headline stem that fail exactly one rule */
    public function nearMisses(TrendingRun $run): array
    {
        $nearMisses = [];
        foreach ($run->entryIds() as $entryId) {
            foreach ($this->overlapsWithEarlier($run, $entryId) as $overlap) {
                $failures = $this->collectFailures($run, $overlap);
                if (\count($failures) === 1 && !$run->sameFeed($overlap->earlierEntryId, $overlap->entryId)) {
                    $nearMisses[] = new NearMissModel($overlap, $failures[0]);
                }
            }
        }

        return $nearMisses;
    }

    /** @return list<string> */
    private function collectFailures(TrendingRun $run, HeadlineOverlapModel $overlap): array
    {
        $failures = [];
        if (!$run->timeline->withinGap($overlap->earlierEntryId, $overlap->entryId)) {
            $failures[] = \sprintf(
                'gap %.1f h > %g h',
                $run->timeline->gapSeconds($overlap->earlierEntryId, $overlap->entryId) / self::SECONDS_PER_HOUR,
                $run->window->maxLinkGapSeconds() / self::SECONDS_PER_HOUR,
            );
        }
        if (!$this->weighsEnough($overlap)) {
            $failures[] = \sprintf('shared weight %.1f < %g', $overlap->sharedWeight, self::MIN_SHARED_WEIGHT);
        }
        if (!$this->sharesEnough($overlap)) {
            $failures[] = \sprintf(
                'share of the lighter entry %s < %g',
                $overlap->formatLighterShare(),
                self::MIN_SHARE_OF_LIGHTER,
            );
        }

        return $failures;
    }

    /** @return list<HeadlineOverlapModel> one per earlier entry sharing a headline stem with this one */
    private function overlapsWithEarlier(TrendingRun $run, int $entryId): array
    {
        $overlaps = [];
        foreach ($run->headlines->sharedWeightsWithEarlier($entryId) as $earlierEntryId => $sharedWeight) {
            $overlaps[] = new HeadlineOverlapModel(
                $earlierEntryId,
                $entryId,
                $sharedWeight,
                self::lighterTotal($run, $earlierEntryId, $entryId),
            );
        }

        return $overlaps;
    }

    private static function lighterTotal(TrendingRun $run, int $oneEntryId, int $otherEntryId): float
    {
        return min($run->headlines->totalWeight($oneEntryId), $run->headlines->totalWeight($otherEntryId));
    }

    private function weighsEnough(HeadlineOverlapModel $overlap): bool
    {
        return $overlap->sharedWeight >= self::MIN_SHARED_WEIGHT;
    }

    private function sharesEnough(HeadlineOverlapModel $overlap): bool
    {
        return $overlap->computeLighterShare() >= self::MIN_SHARE_OF_LIGHTER;
    }
}
