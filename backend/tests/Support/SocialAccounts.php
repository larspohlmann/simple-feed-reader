<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\SocialAccount;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Service\Foundation\Crypto\InstanceSecretCipher;
use App\Service\Social\Social\Crypto\SocialCredentialCipher;

/** In-memory social accounts for unit tests, their secrets sealed with cipher() for their owner. */
final class SocialAccounts
{
    use AssignsEntityIds;

    public const int OWNER_ID = 7;
    public const string APP_PASSWORD = 'abcd-efgh-ijkl-mnop';
    public const string ACCESS_TOKEN = 'token-1234567890';
    public const string LEMMY_JWT = 'test-jwt-not-a-real-token';

    public static function cipher(): SocialCredentialCipher
    {
        return new SocialCredentialCipher(new InstanceSecretCipher(str_repeat('k', 32)));
    }

    public static function owner(): User
    {
        $owner = new User('alice@example.test', new \DateTimeImmutable('2026-07-01 10:00:00'));

        return self::withId($owner, self::OWNER_ID);
    }

    public static function bluesky(): SocialAccount
    {
        return self::blueskyOf(self::owner());
    }

    public static function blueskyOf(User $owner): SocialAccount
    {
        return self::blueskyAs($owner, 'did:plc:alice');
    }

    /** A further Bluesky account of $owner, under another identity. */
    public static function secondBlueskyOf(User $owner): SocialAccount
    {
        return self::blueskyWithHandle($owner, 'did:plc:alice2', '@alice2.bsky.social');
    }

    public static function blueskyAs(User $owner, string $did): SocialAccount
    {
        return self::blueskyWithHandle($owner, $did, '@alice.bsky.social');
    }

    private static function blueskyWithHandle(User $owner, string $did, string $handle): SocialAccount
    {
        return new SocialAccount(
            $owner,
            SocialNetwork::Bluesky,
            $did,
            $handle,
            'https://pds.example.test',
            self::cipher()->seal($owner->requireId(), self::APP_PASSWORD),
            'mnop',
            new \DateTimeImmutable('2026-10-12 10:00:00'),
        );
    }

    public static function mastodon(): SocialAccount
    {
        return self::mastodonOf(self::owner());
    }

    public static function mastodonOf(User $owner): SocialAccount
    {
        return self::mastodonAs($owner, 'alice@mastodon.example');
    }

    public static function mastodonAs(User $owner, string $identity): SocialAccount
    {
        return self::mastodonAt($owner, $identity, 'https://mastodon.example');
    }

    public static function mastodonOn(string $instanceUrl): SocialAccount
    {
        return self::mastodonAt(self::owner(), 'alice@mastodon.example', $instanceUrl);
    }

    public static function mastodonAt(User $owner, string $identity, string $instanceUrl): SocialAccount
    {
        return new SocialAccount(
            $owner,
            SocialNetwork::Mastodon,
            $identity,
            '@' . $identity,
            $instanceUrl,
            self::cipher()->seal($owner->requireId(), self::ACCESS_TOKEN),
            '7890',
            new \DateTimeImmutable('2026-10-12 10:00:00'),
        );
    }

    public static function lemmyOf(User $owner, string $host = 'lemmy.example'): SocialAccount
    {
        return self::lemmyAs($owner, 'lars@' . $host);
    }

    /** A Lemmy account named `name@host`, on the instance at that host. */
    public static function lemmyAs(User $owner, string $identity): SocialAccount
    {
        return new SocialAccount(
            $owner,
            SocialNetwork::Lemmy,
            $identity,
            '@' . $identity,
            'https://' . substr($identity, (int) strpos($identity, '@') + 1),
            self::cipher()->seal($owner->requireId(), self::LEMMY_JWT),
            '',
            new \DateTimeImmutable('2026-10-12 10:00:00'),
        );
    }
}
