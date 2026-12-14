<?php

declare(strict_types=1);

namespace App\Service\Curation\StoryAi\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class StoryAiReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $usable,
        public int $unusable,
        public int $failed,
        public bool $stoppedForTime = false,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0);
    }

    #[\NoDiscard]
    public function withStoppedForTime(): self
    {
        return clone($this, ['stoppedForTime' => true]);
    }

    public function runVerdict(): RunVerdict
    {
        $processed = $this->usable + $this->unusable + $this->failed;
        if (0 === $processed && $this->stoppedForTime) {
            return RunVerdict::OutOfTime;
        }

        return RunVerdict::fromWorkDone($processed);
    }

    /** @param StoryAiOutcomeModel<mixed> $outcome */
    #[\NoDiscard]
    public function counting(StoryAiOutcomeModel $outcome): self
    {
        return match (true) {
            $outcome->isUsable() => clone($this, ['usable' => $this->usable + 1]),
            $outcome->isFailed() => clone($this, ['failed' => $this->failed + 1]),
            default => clone($this, ['unusable' => $this->unusable + 1]),
        };
    }

    #[\NoDiscard]
    public function plus(self $other): self
    {
        return new self(
            $this->usable + $other->usable,
            $this->unusable + $other->unusable,
            $this->failed + $other->failed,
            $this->stoppedForTime || $other->stoppedForTime,
        );
    }

    /** @return array{usable: int, unusable: int, failed: int} */
    public function toLogContext(): array
    {
        return ['usable' => $this->usable, 'unusable' => $this->unusable, 'failed' => $this->failed];
    }
}
