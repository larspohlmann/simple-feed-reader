<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\SocialAccount;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Service\Foundation\Crypto\InstanceSecretCipher;
use App\Service\Library\SavedPosts\Support\SavedFeedUrl;
use App\Service\Social\Social\Crypto\SocialCredentialCipher;

/** For an ApiTestCase that answers the app's outbound social API calls itself. */
trait RoutesSocialApis
{
    use RoutesOutboundApis;

    private const string MASTODON_POST_URL = 'https://mastodon.social/@Gargron/110';

    private function mastodonPostFor(User $user): int
    {
        return $this->mastodonPostOf($user)->requireId();
    }

    private function mastodonPostOf(User $user): Entry
    {
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());

        return $fixtures->persistPost(
            $fixtures->subscribe($user, NetworkFeedSubscriptions::MASTODON_PROFILE),
            self::MASTODON_POST_URL,
            '2026-10-12T10:00:00Z',
        );
    }

    private function savedMastodonPostFor(User $user): int
    {
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $saved = $fixtures->subscribe(
            $user,
            SavedFeedUrl::buildUrl($user->requireId(), SocialNetwork::Mastodon),
            SourceFormat::SAVED,
        );

        return $fixtures->persistPost($saved, self::MASTODON_POST_URL, '2026-10-12T10:00:00Z')->requireId();
    }

    private function mastodonAccountOf(User $user): SocialAccount
    {
        /** @var InstanceSecretCipher $instanceCipher */
        $instanceCipher = self::getContainer()->get(InstanceSecretCipher::class);
        $account = new SocialAccount(
            $user,
            SocialNetwork::Mastodon,
            'alice@mastodon.example',
            '@alice@mastodon.example',
            'https://mastodon.example',
            (new SocialCredentialCipher($instanceCipher))->seal($user->requireId(), SocialAccounts::ACCESS_TOKEN),
            '7890',
            new \DateTimeImmutable('2026-10-12 10:00:00'),
        );
        $this->entityManager()->persist($account);
        $this->entityManager()->flush();

        return $account;
    }

    private function blueskyAccountOf(User $user): SocialAccount
    {
        /** @var InstanceSecretCipher $instanceCipher */
        $instanceCipher = self::getContainer()->get(InstanceSecretCipher::class);
        $account = new SocialAccount(
            $user,
            SocialNetwork::Bluesky,
            'did:plc:alice',
            '@alice.bsky.social',
            'https://pds.example.test',
            (new SocialCredentialCipher($instanceCipher))->seal($user->requireId(), SocialAccounts::APP_PASSWORD),
            'mnop',
            new \DateTimeImmutable('2026-10-12 10:00:00'),
        );
        $this->entityManager()->persist($account);
        $this->entityManager()->flush();

        return $account;
    }

    private function persistLemmyPost(User $user, string $page = 'https://lemmy.example/post/42'): int
    {
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($user, 'https://lemmy.example/feeds/' . md5($page) . '.xml');
        $entry = LemmyPostEntries::buildEntry($subscription->getFeed(), $page);
        $this->entityManager()->persist($entry);
        CanonicalItems::linkAsIngested($this->entityManager(), $entry);
        $this->entityManager()->flush();

        return $entry->requireId();
    }

    private function lemmyAccountOf(User $user, string $host = 'lemmy.example', string $name = 'lars'): SocialAccount
    {
        /** @var InstanceSecretCipher $instanceCipher */
        $instanceCipher = self::getContainer()->get(InstanceSecretCipher::class);
        $account = new SocialAccount(
            $user,
            SocialNetwork::Lemmy,
            $name . '@' . $host,
            '@' . $name . '@' . $host,
            'https://' . $host,
            (new SocialCredentialCipher($instanceCipher))->seal($user->requireId(), SocialAccounts::LEMMY_JWT),
            '',
            new \DateTimeImmutable('2026-10-12 10:00:00'),
        );
        $this->entityManager()->persist($account);
        $this->entityManager()->flush();

        return $account;
    }

    /** @return list<string> */
    private function routesAsked(): array
    {
        return array_map(
            static fn (array $request): string => $request['method'] . ' ' . $request['url'],
            $this->http->requests,
        );
    }
}
