<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Enum\SocialNetwork;
use App\Service\Social\AuthorHandle\AuthorHandles;
use App\Service\Social\Bluesky\BlueskyAuthorHandleRule;
use App\Service\Social\Lemmy\LemmyAuthorHandleRule;
use App\Service\Social\Mastodon\MastodonAuthorHandleRule;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class AuthorHandlesWiring
{
    private function __construct()
    {
    }

    public static function build(): AuthorHandles
    {
        return new AuthorHandles(new ServiceLocator([
            SocialNetwork::Bluesky->value => static fn (): BlueskyAuthorHandleRule => new BlueskyAuthorHandleRule(),
            SocialNetwork::Mastodon->value => static fn (): MastodonAuthorHandleRule => new MastodonAuthorHandleRule(),
            SocialNetwork::Lemmy->value => static fn (): LemmyAuthorHandleRule => new LemmyAuthorHandleRule(),
        ]));
    }
}
