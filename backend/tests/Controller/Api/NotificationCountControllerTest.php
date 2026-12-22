<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Enum\SocialNotificationKind;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialFeeds;
use App\Tests\Support\SocialNotificationRows;
use Symfony\Component\HttpFoundation\Response;

final class NotificationCountControllerTest extends ApiTestCase
{
    private const string ENDPOINT = '/api/me/notifications/count';

    public function testCountsUnseenGroupsPerNetwork(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('notification-count@example.test');
        $other = $this->factory()->create('notification-count-other@example.test');
        $entityManager = $this->entityManager();
        $bluesky = SocialFeeds::persistedAccount($entityManager, SocialAccounts::blueskyOf($user));
        $mastodon = SocialFeeds::persistedAccount($entityManager, SocialAccounts::mastodonOf($user));
        $othersBluesky = SocialFeeds::persistedAccount($entityManager, SocialAccounts::blueskyOf($other));
        $rows = new SocialNotificationRows($entityManager);
        $rows->add($bluesky, SocialNotificationKind::Like, 'at://x/1');
        $rows->add($bluesky, SocialNotificationKind::Like, 'at://x/1');
        $rows->add($bluesky, SocialNotificationKind::Like, 'at://x/2');
        $rows->add($bluesky, SocialNotificationKind::Like, 'at://x/3', seen: true);
        $rows->add($mastodon, SocialNotificationKind::Like, 'https://m.test/1');
        $rows->add($othersBluesky, SocialNotificationKind::Like, 'at://x/4');

        $client->request('GET', self::ENDPOINT, server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['networks' => [
                ['network' => 'bluesky', 'unseenCount' => 2],
                ['network' => 'mastodon', 'unseenCount' => 1],
            ]],
            $this->payload($client),
        );
    }

    public function testAnAccountWithoutNotificationsCountsNone(): void
    {
        $client = self::createClient();
        [$headers] = $this->bearerAndUser('notification-count-none@example.test');

        $client->request('GET', self::ENDPOINT, server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(['networks' => []], $this->payload($client));
    }

    public function testRejectsAnonymous(): void
    {
        $client = self::createClient();

        $client->request('GET', self::ENDPOINT);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }
}
