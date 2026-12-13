<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Content\ArticleSite\Model\ArticleSiteModel;

final class ArticleSiteJson
{
    /** @return array{name: string, url: string, iconUrl: string|null}|null */
    public static function from(?ArticleSiteModel $site): ?array
    {
        if ($site === null) {
            return null;
        }

        return ['name' => $site->name, 'url' => $site->url, 'iconUrl' => $site->iconUrl];
    }
}
