<?php

declare(strict_types=1);

namespace App\Service\Operations\SelfUpdate\Model;

enum RedisDecision: string
{
    case Add = 'add';
    case Decline = 'decline';
}
