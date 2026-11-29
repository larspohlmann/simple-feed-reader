<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Enum\SocialNetwork;
use App\Service\Library\Mute\AuthorHandleRule\AuthorHandleRuleInterface;
use App\Service\Library\Mute\Model\AuthorHandleModel;
use App\Service\Social\Mastodon\Support\MastodonAuthor;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: SocialNetwork::Mastodon->value)]
final readonly class MastodonAuthorHandleRule implements AuthorHandleRuleInterface
{
    public function parseHandle(string $authorUrl): ?AuthorHandleModel
    {
        $identity = MastodonAuthor::parseProfileIdentity($authorUrl);
        if (null === $identity) {
            return null;
        }

        return new AuthorHandleModel($identity, strstr($identity, '@', true) ?: $identity);
    }
}
