<?php

declare(strict_types=1);

namespace App\Http;

final class ForYouCountJson
{
    /** @return array{unreadCount: int} */
    public static function from(int $unreadCount): array
    {
        return ['unreadCount' => $unreadCount];
    }
}
