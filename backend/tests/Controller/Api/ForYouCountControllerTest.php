<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RecommendationEngineKind;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\RecommendationRunFixtures;
use Symfony\Component\HttpFoundation\Response;

final class ForYouCountControllerTest extends ApiTestCase
{
    private const string ENDPOINT = '/api/recommendations/count';

    public function testCountsTheUnreadPicksOnly(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('for-you-count@example.com');
        $this->seedPicks($user);

        $client->request('GET', self::ENDPOINT, server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(['unreadCount' => 1], $this->payload($client));
    }

    public function testAnAccountWithoutPicksCountsNone(): void
    {
        $client = self::createClient();
        [$headers] = $this->bearerAndUser('for-you-count-none@example.com');

        $client->request('GET', self::ENDPOINT, server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(['unreadCount' => 0], $this->payload($client));
    }

    public function testRejectsAnonymous(): void
    {
        $client = self::createClient();

        $client->request('GET', self::ENDPOINT);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function seedPicks(User $user): void
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $feed = new Feed('https://example.com/for-you-count.xml');
        $this->entityManager()->persist($feed);
        $this->entityManager()->persist(new Subscription($user, $feed, $when));
        $readPick = $this->entry($feed, 'read-pick');
        $unreadPick = $this->entry($feed, 'unread-pick');
        $this->entry($feed, 'not-a-pick');
        $state = new EntryState($user, $readPick);
        $state->hide($when);
        $this->entityManager()->persist($state);
        $run = $this->completedRun($user);
        $this->entityManager()->persist(new RecommendationItem($run, $readPick, 1, 'reason'));
        $this->entityManager()->persist(new RecommendationItem($run, $unreadPick, 2, 'reason'));
        $this->entityManager()->flush();
    }

    private function completedRun(User $user): RecommendationRun
    {
        $run = RecommendationRunFixtures::fromContainer(self::getContainer())->createRun($user);
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-08-07T09:05:00Z'));

        return $run;
    }

    private function entry(Feed $feed, string $guid): Entry
    {
        $createdAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $entry = new Entry($feed, $guid, null, $guid, $createdAt, $createdAt);
        $this->entityManager()->persist($entry);

        return $entry;
    }
}
