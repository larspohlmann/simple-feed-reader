<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

final readonly class TrendingTickReportModel
{
    public function __construct(
        public int $userId,
        public \DateTimeImmutable $tickedAt,
        public int $arrivedCount,
        public StoryMatchModel $match,
        public int $durationMilliseconds,
        public int $peakMemoryBytes,
    ) {
    }

    public static function nothingArrived(int $userId, \DateTimeImmutable $tickedAt): self
    {
        return new self($userId, $tickedAt, 0, new StoryMatchModel([], [], 0), 0, 0);
    }

    /**
     * @return array{
     *     userId: int, tickedAt: string, arrived: int, kept: int, created: int, merged: int, durationMs: int,
     *     peakMemoryBytes: int,
     * }
     */
    public function toLogContext(): array
    {
        return [
            'userId' => $this->userId,
            'tickedAt' => $this->tickedAt->format(\DateTimeInterface::ATOM),
            'arrived' => $this->arrivedCount,
            'kept' => $this->match->kept(),
            'created' => $this->match->created(),
            'merged' => $this->match->merged(),
            'durationMs' => $this->durationMilliseconds,
            'peakMemoryBytes' => $this->peakMemoryBytes,
        ];
    }
}
