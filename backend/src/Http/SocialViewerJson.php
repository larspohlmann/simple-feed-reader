<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Social\Social\Model\SocialPostModel;

final class SocialViewerJson
{
    /** @return array{isLiked: bool, isReposted: bool, canRepost: bool, canReply: bool, canQuote: bool, homeUrl: string|null} */
    public static function from(SocialPostModel $post): array
    {
        return [
            'isLiked' => null !== $post->existingLikeId,
            'isReposted' => null !== $post->existingRepostId,
            'canRepost' => $post->canRepost,
            'canReply' => $post->postContext->canReply,
            'canQuote' => $post->postContext->canQuote,
            'homeUrl' => $post->postContext->homeUrl,
        ];
    }
}
