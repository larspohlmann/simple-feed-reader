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
        public int $leftForTime = 0,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0);
    }

    #[\NoDiscard]
    public function addingLeftForTime(int $leftForTime): self
    {
        return clone($this, ['leftForTime' => $this->leftForTime + $leftForTime]);
    }

    public function runVerdict(): RunVerdict
    {
        return RunVerdict::fromWorkDoneAndLeftForTime(
            $this->usable + $this->unusable + $this->failed,
            $this->leftForTime,
        );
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
            $this->leftForTime + $other->leftForTime,
        );
    }

    /** @return array{usable: int, unusable: int, failed: int} */
    public function toLogContext(): array
    {
        return ['usable' => $this->usable, 'unusable' => $this->unusable, 'failed' => $this->failed];
    }
}
