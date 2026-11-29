<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon\Support;

use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;

final class MastodonAuthor
{
    private const string PROFILE_URL = '~^https://([a-z0-9.-]+)/(?:@|users/)([^/?#@]+)/?$~iD';

    public static function name(JsonNodeModel $account): ?string
    {
        return $account->string('display_name') ?? $account->string('acct');
    }

    /** A local account's acct is the bare user name: the profile's host completes it. */
    public static function handle(JsonNodeModel $account): ?string
    {
        $acct = $account->string('acct');
        $host = parse_url((string) $account->string('url'), \PHP_URL_HOST);
        if ($acct === null || str_contains($acct, '@') || !\is_string($host)) {
            return $acct;
        }

        return $acct . '@' . $host;
    }

    public static function mention(JsonNodeModel $account): ?string
    {
        $handle = self::handle($account);

        return null === $handle ? null : '@' . $handle;
    }

    /** The account as a social account identity, which is its handle in lower case. */
    public static function identity(JsonNodeModel $account): ?string
    {
        $handle = self::handle($account);

        return null === $handle ? null : mb_strtolower($handle);
    }

    /** The identity of the account a profile URL names: its `/@user` or `/users/user` page on its own server. */
    public static function parseProfileIdentity(?string $profileUrl): ?string
    {
        if (null === $profileUrl || 1 !== preg_match(self::PROFILE_URL, $profileUrl, $match)) {
            return null;
        }

        return mb_strtolower($match[2] . '@' . $match[1]);
    }

    public static function isPostAuthor(JsonNodeModel $account, ?string $postAuthor): bool
    {
        return $postAuthor !== null
            && \in_array($postAuthor, [$account->string('url'), $account->string('uri')], true);
    }

    public static function avatar(JsonNodeModel $account): ?string
    {
        return AbsoluteHttpUrl::keepIfAbsolute($account->string('avatar_static'))
            ?? AbsoluteHttpUrl::keepIfAbsolute($account->string('avatar'));
    }

    public static function profile(JsonNodeModel $account): ?string
    {
        return AbsoluteHttpUrl::keepIfAbsolute($account->string('url'));
    }

    private function __construct()
    {
    }
}
