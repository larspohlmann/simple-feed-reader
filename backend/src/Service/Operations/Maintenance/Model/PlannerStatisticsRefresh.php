<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\Model;

enum PlannerStatisticsRefresh
{
    case Skipped;
    case Refreshed;
    case Failed;
}
