<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

enum PlannerStatisticsRefresh implements VerdictReportInterface
{
    case Skipped;
    case SkippedForTime;
    case Refreshed;
    case Failed;

    public function runVerdict(): RunVerdict
    {
        return match ($this) {
            self::Refreshed => RunVerdict::Worked,
            self::Skipped => RunVerdict::NothingDue,
            self::SkippedForTime => RunVerdict::OutOfTime,
            self::Failed => RunVerdict::Failed,
        };
    }
}
