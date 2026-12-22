<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\YourStreamEntry;
use App\Entity\YourStreamState;
use App\Entity\YourStreamTuning;
use App\Enum\YourStreamPrecision;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\StoresYourStreamTuning;
use Symfony\Component\HttpFoundation\Response;

final class YourStreamCountControllerTest extends ApiTestCase
{
    use StoresYourStreamTuning;

    private const string ENDPOINT = '/api/entries/your-stream/count';

    public function testCountsUnreadAndAllMatches(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('stream-count@example.com');
        $this->seedMatches($user);

        $client->request('GET', self::ENDPOINT, server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(['available' => true, 'unreadCount' => 2, 'entryCount' => 3], $this->payload($client));
    }

    public function testADisabledStreamIsUnavailable(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('stream-count-off@example.com');
        $this->seedMatches($user);
        $this->storeYourStreamTuning($user, new YourStreamTuning(false, YourStreamPrecision::Balanced));

        $client->request('GET', self::ENDPOINT, server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(['available' => false, 'unreadCount' => 0, 'entryCount' => 0], $this->payload($client));
    }

    public function testRejectsAnonymous(): void
    {
        $client = self::createClient();

        $client->request('GET', self::ENDPOINT);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function seedMatches(User $user): void
    {
        $at = new \DateTimeImmutable('2026-11-27T08:00:00Z');
        $feed = new Feed('https://example.com/stream-count.xml');
        $this->entityManager()->persist($feed);
        $this->entityManager()->persist(new Subscription($user, $feed, $at));
        $this->entityManager()->persist(new YourStreamState($user, 0));
        $entries = [];
        foreach (['one', 'two', 'three'] as $guid) {
            $entry = new Entry($feed, $guid, null, $guid, $at, $at);
            $this->entityManager()->persist($entry);
            $matchedAt = new \DateTimeImmutable('2026-11-27 12:00:00');
            $this->entityManager()->persist(new YourStreamEntry($user, $entry, $matchedAt, 1.0, 'stem'));
            $entries[] = $entry;
        }
        $state = new EntryState($user, $entries[0]);
        $state->hide($at);
        $this->entityManager()->persist($state);
        $this->entityManager()->flush();
    }
}
