<?php

declare(strict_types=1);

namespace App\Service\Social\Lemmy;

use App\Enum\SocialNetwork;
use App\Service\Library\Mute\AuthorHandleRule\AuthorHandleRuleInterface;
use App\Service\Library\Mute\Model\AuthorHandleModel;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: SocialNetwork::Lemmy->value)]
final readonly class LemmyAuthorHandleRule implements AuthorHandleRuleInterface
{
    private const string PROFILE_URL = '~^https://([a-z0-9.-]+)/u/([^/?#@]+)/?$~iD';

    public function parseHandle(string $authorUrl): ?AuthorHandleModel
    {
        if (1 !== preg_match(self::PROFILE_URL, $authorUrl, $match)) {
            return null;
        }
        $name = mb_strtolower($match[2]);

        return new AuthorHandleModel($name . '@' . mb_strtolower($match[1]), $name);
    }
}
