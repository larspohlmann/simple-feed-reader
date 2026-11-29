<?php

declare(strict_types=1);

namespace App\Service\Sourcing\Discovery\ShareLinkFeed;

use App\Service\Foundation\Url\Support\UrlQuery;
use App\Service\Foundation\Url\Support\YouTubeUrl;

/**
 * A playlist page advertises no feed, although YouTube serves one under the playlist's id. A video watched inside a
 * playlist is the playlist's link; a list without a feed (a mix, Watch Later) falls back to the watch page.
 */
final readonly class YouTubePlaylistFeed implements ShareLinkFeedInterface
{
    private const array PLAYLIST_PATHS = ['/playlist', '/watch'];

    private const string LIST_ID = '#^[A-Za-z0-9_-]+\z#';

    private const string PLAYLIST_FEED = 'https://www.youtube.com/feeds/videos.xml?playlist_id=%s';

    public function feedUrl(string $enteredUrl): ?string
    {
        if (!$this->isPlaylistPage($enteredUrl)) {
            return null;
        }

        $query = UrlQuery::parseParameters($enteredUrl);
        $listId = $query['list'] ?? null;

        return \is_string($listId) && 1 === preg_match(self::LIST_ID, $listId)
            ? sprintf(self::PLAYLIST_FEED, $listId)
            : null;
    }

    private function isPlaylistPage(string $enteredUrl): bool
    {
        if (YouTubeUrl::isComHost((string) parse_url($enteredUrl, PHP_URL_HOST))) {
            $path = rtrim((string) parse_url($enteredUrl, PHP_URL_PATH), '/');

            return \in_array($path, self::PLAYLIST_PATHS, true);
        }

        return YouTubeUrl::isShareLink($enteredUrl);
    }
}
