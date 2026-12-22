<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Curation\YourStream\Model\YourStreamTallyModel;

final class YourStreamTallyJson
{
    /** @return array{available: bool, unreadCount: int, entryCount: int} */
    public static function from(YourStreamTallyModel $tally): array
    {
        return [
            'available' => $tally->available,
            'unreadCount' => $tally->unreadCount,
            'entryCount' => $tally->entryCount,
        ];
    }
}
