<?php

declare(strict_types=1);

namespace App\Service\Library\Search\Membership\Support;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;

final class WalkVerdict
{
    private function __construct()
    {
    }

    public static function fromCounts(
        int $membersSwept,
        int $entriesScanned,
        bool $caughtUp,
        bool $stoppedForTime,
    ): RunVerdict {
        if ($entriesScanned > 0) {
            return RunVerdict::Worked;
        }
        if ($stoppedForTime) {
            return RunVerdict::OutOfTime;
        }
        if (!$caughtUp) {
            return RunVerdict::Failed;
        }

        return RunVerdict::fromWorkDone($membersSwept);
    }
}
