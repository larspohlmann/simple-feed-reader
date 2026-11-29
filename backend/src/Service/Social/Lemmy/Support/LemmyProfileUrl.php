<?php

declare(strict_types=1);

namespace App\Service\Social\Lemmy\Support;

use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;

final class LemmyProfileUrl
{
    private const string PROFILE_URL = '~^https://([a-z0-9.-]+)/u/([^/?#@]+)/?$~iD';

    /** `https://host/u/name` as `name@host`, the host in lower case and the name as written; null for any other URL. */
    public static function parseHandle(string $url): ?AuthorHandleModel
    {
        if (1 !== preg_match(self::PROFILE_URL, $url, $match)) {
            return null;
        }

        return new AuthorHandleModel($match[2] . '@' . mb_strtolower($match[1]), $match[2]);
    }

    private function __construct()
    {
    }
}
