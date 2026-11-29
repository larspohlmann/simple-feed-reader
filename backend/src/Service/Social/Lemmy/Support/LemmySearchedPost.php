<?php

declare(strict_types=1);

namespace App\Service\Social\Lemmy\Support;

use App\Service\Foundation\Text\Support\PlainText;
use App\Service\Social\Social\Model\SearchedPostModel;

final class LemmySearchedPost
{
    public static function buildSearchedPost(string $title, ?string $contentHtml, ?string $authorUrl): SearchedPostModel
    {
        return new SearchedPostModel(
            self::parseAuthorNames($authorUrl),
            [$title, PlainText::fromHtmlBlocks($contentHtml) ?? ''],
        );
    }

    /** @return list<string> */
    private static function parseAuthorNames(?string $authorUrl): array
    {
        $handle = null === $authorUrl ? null : LemmyProfileUrl::parseHandle($authorUrl);

        return null === $handle ? [] : [$handle->full, $handle->name];
    }

    private function __construct()
    {
    }
}
