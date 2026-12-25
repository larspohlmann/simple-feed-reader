<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Pass;

use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\ShownRowModel;
use App\Service\Curation\Trending\Model\StoryHeadingModel;
use App\Service\Curation\Trending\Model\TrendingStoryCardModel;

/** The lookups one reader's cards are cut from. */
final readonly class StoryCardSource
{
    /**
     * @param array<int, list<int>> $entryIdsByStory
     * @param array<int, list<int>> $postIdsByStory
     * @param array<int, ShownRowModel> $rowsByEntryId
     * @param array<int, int> $viewedStories
     * @param array<int, int> $followedStories
     * @param array<int, StoryHeadingModel> $headingsByStory
     * @param array<int, int> $memberCountsByStory
     */
    public function __construct(
        private array $entryIdsByStory,
        private array $postIdsByStory,
        private array $rowsByEntryId,
        private array $viewedStories,
        private array $followedStories,
        private array $headingsByStory,
        private array $memberCountsByStory,
    ) {
    }

    /**
     * @param list<RankedStoryModel> $ranked
     *
     * @return list<TrendingStoryCardModel> a story with no row the reader can see is left out
     */
    public function buildCards(array $ranked): array
    {
        $cards = [];
        foreach ($ranked as $story) {
            $rows = $this->findRows($this->entryIdsByStory[$story->storyId] ?? []);
            if ($rows === []) {
                continue;
            }
            $card = TrendingStoryCardModel::fromRows(
                $rows,
                $story
                    ->headed($this->headingsByStory[$story->storyId] ?? null)
                    ->withMemberCount($this->memberCountsByStory[$story->storyId] ?? 0),
                isset($this->viewedStories[$story->storyId]),
                isset($this->followedStories[$story->storyId]),
            );
            $cards[] = $card->withPosts($rows, $this->findRows($this->postIdsByStory[$story->storyId] ?? []));
        }

        return $cards;
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<ShownRowModel> those the reader can see
     */
    private function findRows(array $entryIds): array
    {
        return array_values(array_intersect_key($this->rowsByEntryId, array_flip($entryIds)));
    }
}
