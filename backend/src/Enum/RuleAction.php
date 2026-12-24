<?php

declare(strict_types=1);

namespace App\Enum;

enum RuleAction: string
{
    case Mute = 'mute';
    case Label = 'label';
}
