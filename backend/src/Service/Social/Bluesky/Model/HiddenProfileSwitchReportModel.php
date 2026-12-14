<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class HiddenProfileSwitchReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $started,
        public int $finished,
        public int $waiting = 0,
        public int $leftForTime = 0,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0);
    }

    public static function outOfTime(): self
    {
        return new self(0, 0, 0, 1);
    }

    public function runVerdict(): RunVerdict
    {
        return RunVerdict::fromWorkDoneAndLeftForTime(
            $this->started + $this->finished + $this->waiting,
            $this->leftForTime,
        );
    }

    #[\NoDiscard]
    public function counting(HiddenProfileMoveOutcome $outcome): self
    {
        return match ($outcome) {
            HiddenProfileMoveOutcome::Started => clone($this, ['started' => $this->started + 1]),
            HiddenProfileMoveOutcome::Finished => clone($this, ['finished' => $this->finished + 1]),
            HiddenProfileMoveOutcome::Waiting => clone($this, ['waiting' => $this->waiting + 1]),
            HiddenProfileMoveOutcome::Skipped => $this,
        };
    }

    public function isIdle(): bool
    {
        return 0 === $this->started + $this->finished + $this->waiting;
    }

    /** @return array{started: int, finished: int, waiting: int} */
    public function toLogContext(): array
    {
        return ['started' => $this->started, 'finished' => $this->finished, 'waiting' => $this->waiting];
    }
}
