<?php

declare(strict_types=1);

namespace App\Service\Library\Subscription\Model;

enum BulkSkipReason: string
{
    case Invalid = 'invalid';
    case AlreadySubscribed = 'already_subscribed';
    case OverLimit = 'over_limit';
}
