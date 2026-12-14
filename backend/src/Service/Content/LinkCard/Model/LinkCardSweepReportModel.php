<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class LinkCardSweepReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $considered,
        public int $completed,
        public bool $stoppedForTime = false,
    ) {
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

        return RunVerdict::fromWorkDone($this->completed);
    }

    /** @return array{considered: int, completed: int} */
    public function toLogContext(): array
    {
        return ['considered' => $this->considered, 'completed' => $this->completed];
    }
}
