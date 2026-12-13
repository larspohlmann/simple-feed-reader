<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\StoredStoryModel;
use App\Service\Curation\Trending\Model\StoryAssignmentModel;
use App\Service\Curation\Trending\Model\StoryLinkModel;
use App\Service\Curation\Trending\Model\StoryMatchModel;
use App\Service\Curation\Trending\Model\StoryMergeModel;
use App\Service\Curation\Trending\Model\TrendingStoryModel;
use App\Service\Curation\Trending\Pass\LinkedPairs;
use App\Service\Curation\Trending\Pass\StoryGroups;
use App\Service\Curation\Trending\Pass\TrendingRun;

/**
 * Groups a tick's arrived entries into the day window's stored stories with the full build's join and merge tests
 * (#2906). An entry the window already places never moves.
 */
final readonly class StoryTickGrouping
{
    public function __construct(private StoryLinks $storyLinks)
    {
    }

    /**
     * @param list<int>              $arrivedEntryIds
     * @param array<int, int>        $placedStoryByEntry entry id => the stored story the day window places it in
     * @param list<StoredStoryModel> $stored             with their members, placed in the day window or not
     */
    public function group(
        TrendingRun $run,
        array $arrivedEntryIds,
        array $placedStoryByEntry,
        array $stored,
    ): StoryMatchModel {
        $placedStoryByEntry = array_intersect_key($placedStoryByEntry, array_flip($run->entryIds()));
        $arrived = array_values(array_filter(
            $arrivedEntryIds,
            static fn (int $entryId): bool => !isset($placedStoryByEntry[$entryId]),
        ));
        if ($arrived === []) {
            return new StoryMatchModel([], [], 0);
        }
        $arrivedLinks = $this->storyLinks->touching($run, $arrived);
        $membersByStory = self::collectCandidateMembers($arrivedLinks, $placedStoryByEntry);
        $arrivedSet = array_flip($arrived);
        $touchedGroups = array_values(array_filter(
            $this->buildGroups($run, $arrivedLinks, $membersByStory),
            static fn (array $members): bool => array_intersect_key(array_flip($members), $arrivedSet) !== [],
        ));

        return self::buildMatch(
            array_map($run->buildStory(...), $touchedGroups),
            $placedStoryByEntry,
            self::collectStoriesByMember($stored),
        );
    }

    /**
     * @param list<StoredStoryModel> $stored
     *
     * @return array<int, list<int>> entry id => the stored stories holding it
     */
    private static function collectStoriesByMember(array $stored): array
    {
        $storiesByMember = [];
        foreach ($stored as $story) {
            foreach ($story->entryIds as $entryId) {
                $storiesByMember[$entryId][] = $story->id;
            }
        }

        return $storiesByMember;
    }

    /**
     * @param list<StoryLinkModel> $arrivedLinks
     * @param array<int, int>      $placedStoryByEntry
     *
     * @return array<int, non-empty-list<int>> story id => its placed entries, for every story a link reaches
     */
    private static function collectCandidateMembers(array $arrivedLinks, array $placedStoryByEntry): array
    {
        $candidates = [];
        foreach ($arrivedLinks as $link) {
            foreach ([$link->firstEntryId, $link->secondEntryId] as $entryId) {
                if (isset($placedStoryByEntry[$entryId])) {
                    $candidates[$placedStoryByEntry[$entryId]] = true;
                }
            }
        }
        $membersByStory = [];
        foreach ($placedStoryByEntry as $entryId => $storyId) {
            if (isset($candidates[$storyId])) {
                $membersByStory[$storyId][] = $entryId;
            }
        }

        return $membersByStory;
    }

    /**
     * @param list<StoryLinkModel>            $arrivedLinks
     * @param array<int, non-empty-list<int>> $membersByStory
     *
     * @return list<non-empty-list<int>>
     */
    private function buildGroups(TrendingRun $run, array $arrivedLinks, array $membersByStory): array
    {
        $samples = array_merge(...array_map(
            static fn (array $members): array => $run->timeline->pickNewest($members, StoryGroups::SAMPLE_SIZE),
            array_values($membersByStory),
        ));
        $sampleLinks = $this->storyLinks->touching($run, $samples);
        $groups = new StoryGroups($run, LinkedPairs::fromLinks([...$arrivedLinks, ...$sampleLinks]));
        foreach ($membersByStory as $members) {
            $groups->seed($members);
        }
        usort($arrivedLinks, StoryLinkModel::compare(...));
        foreach ($arrivedLinks as $link) {
            $groups->consider($link);
        }

        return $groups->groups();
    }

    /**
     * @param list<TrendingStoryModel> $groups every group holding an arrived entry
     * @param array<int, int>          $placedStoryByEntry
     * @param array<int, list<int>>    $storiesByMember
     */
    private static function buildMatch(
        array $groups,
        array $placedStoryByEntry,
        array $storiesByMember,
    ): StoryMatchModel {
        $assignments = [];
        $merges = [];
        foreach ($groups as $story) {
            $placedMembers = array_values(array_filter(
                $story->entryIds(),
                static fn (int $entryId): bool => isset($placedStoryByEntry[$entryId]),
            ));
            if ($placedMembers === [] && $story->outletCount() < TrendingWindow::MULTIPLE_SOURCES) {
                continue;
            }
            $storyIds = array_values(array_unique(array_map(
                static fn (int $entryId): int => $placedStoryByEntry[$entryId],
                $placedMembers,
            )));
            sort($storyIds);
            $merges = [...$merges, ...self::buildMerges($storyIds)];
            $assignments[] = new StoryAssignmentModel(
                $story,
                $storyIds[0] ?? null,
                self::pickStoredMembers($story, $storyIds, $storiesByMember),
            );
        }

        return new StoryMatchModel($assignments, $merges, 0);
    }

    /**
     * A member the day window does not place yet, such as one a week build added, is held all the same.
     *
     * @param list<int>             $storyIds the survivor and the stories merged into it
     * @param array<int, list<int>> $storiesByMember
     *
     * @return list<int>
     */
    private static function pickStoredMembers(TrendingStoryModel $group, array $storyIds, array $storiesByMember): array
    {
        return array_values(array_filter(
            $group->entryIds(),
            static fn (int $entryId): bool => array_intersect($storiesByMember[$entryId] ?? [], $storyIds) !== [],
        ));
    }

    /**
     * @param list<int> $storyIds ascending; the first, the oldest, survives
     *
     * @return list<StoryMergeModel>
     */
    private static function buildMerges(array $storyIds): array
    {
        if ($storyIds === []) {
            return [];
        }

        return array_map(
            static fn (int $mergedId): StoryMergeModel => new StoryMergeModel($storyIds[0], $mergedId),
            \array_slice($storyIds, 1),
        );
    }
}
