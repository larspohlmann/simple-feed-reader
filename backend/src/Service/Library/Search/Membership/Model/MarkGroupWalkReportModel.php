<?php

declare(strict_types=1);

namespace App\Service\Library\Search\Membership\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class MarkGroupWalkReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $membersSwept,
        public int $entriesScanned,
        public int $matchesInserted,
        public bool $caughtUp,
        public bool $stoppedForTime,
    ) {
    }

    public function runVerdict(): RunVerdict
    {
        if ($this->entriesScanned > 0) {
            return RunVerdict::Worked;
        }
        if ($this->stoppedForTime) {
            return RunVerdict::OutOfTime;
        }
        if (!$this->caughtUp) {
            return RunVerdict::Failed;
        }

        return RunVerdict::fromWorkDone($this->membersSwept);
    }
}
