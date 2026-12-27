<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

final readonly class RankedStoryModel
{
    /** @param int $outletCount article sites plus sharing accounts */
    public function __construct(
        public int $storyId,
        public int $outletCount,
        public \DateTimeImmutable $lastSeen,
        public StoryLifespanModel $lifespan,
        public NewSourcesModel $newSources,
        public ?StoryHeadingModel $heading = null,
        public int $memberCount = 0,
    ) {
    }

    public function isRising(): bool
    {
        return $this->newSources->isRising();
    }

    #[\NoDiscard]
    public function headed(?StoryHeadingModel $heading): self
    {
        return clone($this, ['heading' => $heading]);
    }

    #[\NoDiscard]
    public function withMemberCount(int $memberCount): self
    {
        return clone($this, ['memberCount' => $memberCount]);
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
