<?php

declare(strict_types=1);

namespace App\Enum;

enum PlannedTaskMissReason: string
{
    case NoTimeLeft = 'no_time_left';
    case RefreshAborted = 'refresh_aborted';
}
