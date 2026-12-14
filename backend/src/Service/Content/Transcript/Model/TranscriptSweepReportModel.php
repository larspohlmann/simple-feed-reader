<?php

declare(strict_types=1);

namespace App\Service\Content\Transcript\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class TranscriptSweepReportModel implements VerdictReportInterface
{
    public function __construct(public int $claimed, public int $filled, public bool $stoppedForTime = false)
    {
    }

    public static function none(): self
    {
        return new self(0, 0);
    }

    public static function outOfTime(): self
    {
        return new self(0, 0, true);
    }

    public function runVerdict(): RunVerdict
    {
        if ($this->stoppedForTime) {
            return RunVerdict::OutOfTime;
        }

        return RunVerdict::fromWorkDone($this->claimed);
    }

    /** @return array{claimed: int, filled: int} */
    public function toLogContext(): array
    {
        return ['claimed' => $this->claimed, 'filled' => $this->filled];
    }
}
