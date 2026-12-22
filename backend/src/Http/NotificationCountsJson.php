<?php

declare(strict_types=1);

namespace App\Http;

use App\Enum\SocialNetwork;

final class NotificationCountsJson
{
    /**
     * @param array<string, int> $unseenByNetwork
     *
     * @return array{networks: list<array{network: string, unseenCount: int}>}
     */
    public static function from(array $unseenByNetwork): array
    {
        $networks = [];
        foreach (SocialNetwork::cases() as $network) {
            if (isset($unseenByNetwork[$network->value])) {
                $networks[] = ['network' => $network->value, 'unseenCount' => $unseenByNetwork[$network->value]];
            }
        }

        return ['networks' => $networks];
    }
}
