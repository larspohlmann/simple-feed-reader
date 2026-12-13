<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Service\Curation\Trending\Model\GroupProfileModel;
use App\Service\Curation\Trending\Model\StoryMemberModel;
use App\Service\Curation\Trending\Model\TrendingStoryModel;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Service\Curation\Trending\Support\GroupProfiles;

/** Single linkage over the fixed profiles of the week's stories: A~B and B~C put A, B and C in one saga. */
final readonly class StorySagas
{
    public const float SAGA_SIMILARITY = 0.2;
    public const int MIN_OUTLETS = 3;

    /**
     * @param list<TrendingStoryModel> $stories
     *
     * @return list<TrendingStoryModel> each saga in the place of its earliest story
     */
    public function joinSagas(TrendingRun $run, array $stories): array
    {
        $sagaRoots = $this->linkSimilarStories($this->buildProfiles($run, $stories));
        $sagas = [];
        foreach ($stories as $position => $story) {
            $sagas[$sagaRoots[$position] ?? $position][] = $story;
        }

        return array_values(array_map($this->joinStories(...), $sagas));
    }

    /**
     * @param list<TrendingStoryModel> $stories
     *
     * @return array<int, GroupProfileModel> by story position, only stories spanning MIN_OUTLETS
     */
    private function buildProfiles(TrendingRun $run, array $stories): array
    {
        $profiles = [];
        foreach ($stories as $position => $story) {
            if ($story->outletCount() >= self::MIN_OUTLETS) {
                $profiles[$position] = GroupProfiles::build($run, $story->entryIds());
            }
        }

        return $profiles;
    }

    /**
     * @param array<int, GroupProfileModel> $profiles
     *
     * @return array<int, int> story position => position of its saga's root
     */
    private function linkSimilarStories(array $profiles): array
    {
        $parents = array_combine(array_keys($profiles), array_keys($profiles));
        foreach ($this->groupPositionsByStem($profiles) as $positions) {
            $count = \count($positions);
            for ($index = 0; $index < $count; ++$index) {
                for ($other = $index + 1; $other < $count; ++$other) {
                    $lower = $positions[$index];
                    $higher = $positions[$other];
                    $lowerRoot = self::findRoot($parents, $lower);
                    $higherRoot = self::findRoot($parents, $higher);
                    if ($lowerRoot !== $higherRoot && $this->areSimilar($profiles, $lower, $higher)) {
                        $parents[$higherRoot] = $lowerRoot;
                    }
                }
            }
        }

        return array_map(static fn (int $position): int => self::findRoot($parents, $position), $parents);
    }

    /** @param array<int, GroupProfileModel> $profiles */
    private function areSimilar(array $profiles, int $left, int $right): bool
    {
        return $profiles[$left]->computeSimilarity($profiles[$right]) >= self::SAGA_SIMILARITY;
    }

    /**
     * @param array<int, GroupProfileModel> $profiles
     *
     * @return array<int|string, list<int>> stem id => positions of the stories whose profile holds it
     */
    private function groupPositionsByStem(array $profiles): array
    {
        $positionsByStem = [];
        foreach ($profiles as $position => $profile) {
            foreach (array_keys($profile->stemWeights) as $stemId) {
                $positionsByStem[$stemId][] = $position;
            }
        }

        return $positionsByStem;
    }

    /** @param array<int, int> $parents */
    private static function findRoot(array $parents, int $position): int
    {
        while ($parents[$position] !== $position) {
            $position = $parents[$position];
        }

        return $position;
    }

    /** @param non-empty-list<TrendingStoryModel> $stories */
    private function joinStories(array $stories): TrendingStoryModel
    {
        if (\count($stories) === 1) {
            return $stories[0];
        }
        $members = array_merge(...array_map(
            static fn (TrendingStoryModel $story): array => $story->members,
            $stories,
        ));
        usort(
            $members,
            static fn (StoryMemberModel $left, StoryMemberModel $right): int => $left->entryId <=> $right->entryId,
        );

        return new TrendingStoryModel(
            $members,
            min(array_map(static fn (TrendingStoryModel $story): \DateTimeImmutable => $story->firstSeen, $stories)),
            max(array_map(static fn (TrendingStoryModel $story): \DateTimeImmutable => $story->lastSeen, $stories)),
        );
    }
}
