<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Library\Subscription\Model\SubscriptionTalliesModel;
use App\Service\Library\Subscription\Model\UnreadTotalsModel;
use App\Service\Library\Subscription\Model\YourStreamTallyModel;

final class SubscriptionTallies
{
    /** @param array<string, int> $notificationsUnseen */
    public static function buildEmpty(array $notificationsUnseen = []): SubscriptionTalliesModel
    {
        return new SubscriptionTalliesModel(
            [],
            [],
            ['favorites' => 0, 'kept' => 0, 'shared' => 0, 'viewed' => 0, 'liked' => 0],
            new UnreadTotalsModel(0, [], [], [], 0, ['tags' => 0, 'feeds' => 0]),
            $notificationsUnseen,
            YourStreamTallyModel::unavailable(),
        );
    }
}
