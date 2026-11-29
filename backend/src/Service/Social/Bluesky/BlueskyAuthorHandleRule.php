<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky;

use App\Enum\SocialNetwork;
use App\Service\Social\AuthorHandle\AuthorHandleRule\AuthorHandleRuleInterface;
use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;
use App\Service\Social\Bluesky\Support\BlueskyActor;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: SocialNetwork::Bluesky->value)]
final readonly class BlueskyAuthorHandleRule implements AuthorHandleRuleInterface
{
    private const string PROFILE_URL = '~^https://bsky\.app/profile/([^/?#]+)/?$~iD';

    public function parseHandle(string $authorUrl): ?AuthorHandleModel
    {
        if (1 !== preg_match(self::PROFILE_URL, $authorUrl, $match) || BlueskyActor::isDid($match[1])) {
            return null;
        }
        $handle = strtolower($match[1]);

        return new AuthorHandleModel($handle, explode('.', $handle)[0]);
    }
}
