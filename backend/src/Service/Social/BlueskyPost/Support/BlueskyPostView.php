<?php

declare(strict_types=1);

namespace App\Service\Social\BlueskyPost\Support;

use App\Service\Foundation\Json\Model\JsonNodeModel;

final class BlueskyPostView
{
    public static function hasReplies(JsonNodeModel $post): bool
    {
        return ($post->int('replyCount') ?? 0) > 0;
    }

    /** The web address of the post a post view answers, its AT URI when it has none; null when it answers none. */
    public static function parseParentUrl(JsonNodeModel $post): ?string
    {
        $parentUri = $post->node('record')->node('reply')->node('parent')->string('uri');

        return null === $parentUri ? null : AtPostUri::webUrl($parentUri) ?? $parentUri;
    }

    private function __construct()
    {
    }
}
