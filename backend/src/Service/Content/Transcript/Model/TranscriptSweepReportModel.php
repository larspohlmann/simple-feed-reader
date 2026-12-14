<?php

declare(strict_types=1);

namespace App\Service\Content\Transcript\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class TranscriptSweepReportModel implements VerdictReportInterface
{
    public function __construct(public int $claimed, public int $filled, public int $leftForTime = 0)
    {
    }

    public static function none(): self
    {
        return new self(0, 0);
    }

    public static function outOfTime(): self
    {
        return new self(0, 0, 1);
    }

    public function runVerdict(): RunVerdict
    {
        return RunVerdict::fromWorkDoneAndLeftForTime($this->claimed, $this->leftForTime);
    }

    /** @return array{claimed: int, filled: int} */
    public function toLogContext(): array
    {
        return ['claimed' => $this->claimed, 'filled' => $this->filled];
    }
}
