<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\SocialAccount;
use App\Enum\SocialNotificationKind;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\SocialAccounts;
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
        $bluesky = $this->persisted(SocialAccounts::blueskyOf($user));
        $mastodon = $this->persisted(SocialAccounts::mastodonOf($user));
        $othersBluesky = $this->persisted(SocialAccounts::blueskyOf($other));
        $rows = new SocialNotificationRows($this->entityManager());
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

    private function persisted(SocialAccount $account): SocialAccount
    {
        $this->entityManager()->persist($account);
        $this->entityManager()->flush();

        return $account;
    }
}
