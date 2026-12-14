<?php

declare(strict_types=1);

namespace App\Enum;

enum PlannedTaskDriver: string
{
    case Scheduler = 'scheduler';
    case Tick = 'tick';
}
