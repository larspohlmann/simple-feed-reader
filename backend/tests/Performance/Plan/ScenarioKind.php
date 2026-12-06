<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

enum ScenarioKind: string
{
    case Request = 'request';
    case Background = 'background';
}
