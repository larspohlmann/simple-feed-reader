<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky\Support;

use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Social\Bluesky\Support\BlueskyRecordUri;

/** The app.bsky.feed.defs#postView the AppView will answer for a post it has not indexed yet. */
final class UnindexedPostView
{
    private function __construct()
    {
    }

    /** @param array<string, mixed> $record the record as sent, createdAt included */
    public static function build(string $uri, array $record, JsonNodeModel $profile): JsonNodeModel
    {
        return JsonNodeModel::fromValue([
            'uri' => $uri,
            'author' => [
                'did' => $profile->string('did'),
                'handle' => $profile->string('handle'),
                'displayName' => $profile->string('displayName'),
                'avatar' => $profile->string('avatar'),
            ],
            'record' => ['$type' => BlueskyRecordUri::POST, ...$record],
            'likeCount' => 0,
            'repostCount' => 0,
            'replyCount' => 0,
            'quoteCount' => 0,
            'viewer' => [],
            'indexedAt' => $record['createdAt'] ?? null,
        ]);
    }
}
