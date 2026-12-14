<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask\Model;

enum PlannedTaskStatus: string
{
    case OnTime = 'on_time';
    case Late = 'late';
    case PilingUp = 'piling_up';
    case Failing = 'failing';
}
