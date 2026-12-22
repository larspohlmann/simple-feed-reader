<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Library\Subscription\Model\SubscriptionTalliesModel;
use App\Service\Library\Subscription\Model\UnreadTotalsModel;

final class SubscriptionTallies
{
    public static function buildEmpty(): SubscriptionTalliesModel
    {
        return new SubscriptionTalliesModel(
            [],
            [],
            ['favorites' => 0, 'kept' => 0, 'shared' => 0, 'viewed' => 0, 'liked' => 0],
            new UnreadTotalsModel(0, [], [], [], ['tags' => 0, 'feeds' => 0]),
        );
    }
}
