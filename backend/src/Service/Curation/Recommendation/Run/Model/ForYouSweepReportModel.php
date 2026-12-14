<?php

declare(strict_types=1);

namespace App\Service\Curation\Recommendation\Run\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

/**
 * One For You sweep: the runs it started, the active runs it advanced one tick, and the runs still active after, for
 * recommendation runs and profile runs apart.
 */
final readonly class ForYouSweepReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $startedRuns,
        public int $advancedRuns,
        public int $activeRuns,
        public int $startedProfileRuns = 0,
        public int $advancedProfileRuns = 0,
        public int $activeProfileRuns = 0,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0);
    }

    public function runVerdict(): RunVerdict
    {
        return RunVerdict::fromWorkDone(
            $this->startedRuns + $this->advancedRuns + $this->startedProfileRuns + $this->advancedProfileRuns,
        );
    }
}
