<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

final readonly class RankedStoryModel
{
    /** @param int $outletCount the reader's sources: their article sites (a member without one counts by its feed) and the accounts whose posts share a card */
    public function __construct(
        public int $storyId,
        public int $outletCount,
        public \DateTimeImmutable $lastSeen,
        public StoryLifespanModel $lifespan,
        public ?StoryHeadingModel $heading = null,
    ) {
    }

    #[\NoDiscard]
    public function headed(?StoryHeadingModel $heading): self
    {
        return clone($this, ['heading' => $heading]);
    }

    /**
     * @param list<self> $stories
     *
     * @return list<int>
     */
    public static function collectStoryIds(array $stories): array
    {
        return array_map(static fn (self $story): int => $story->storyId, $stories);
    }
}
