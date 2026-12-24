<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Dto\Entry\EntryStatesRequest;
use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\Subscription;
use App\Enum\TrendingWindow;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\SeedsFeedEntries;
use App\Tests\Support\TrendingFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class EntryStatesControllerTest extends ApiTestCase
{
    use NamesLabels;
    use SeedsFeedEntries;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    public function testReturnsTheStateOfEachVisibleEntry(): void
    {
        [$headers, $user] = $this->bearerAndUser('states-visible@example.com');
        $subscription = $this->seedFeedWithEntries($user, 3);
        $favorite = $this->entryWithGuid($subscription, 'g1');
        $kept = $this->entryWithGuid($subscription, 'g2');
        $labelled = $this->entryWithGuid($subscription, 'g3');
        $this->patchState($headers, $favorite, ['isFavorite' => true]);
        $this->patchState($headers, $kept, ['isKept' => true]);
        $this->entityManager()->persist(new EntryLabel(
            $this->labelNamed($user, 'Read later'),
            $this->entryWithGuid($subscription, 'g3'),
            new \DateTimeImmutable('2026-12-24T10:00:00Z'),
        ));
        $this->entityManager()->flush();

        $this->postStates($headers, [$favorite->requireId(), $kept->requireId(), $labelled->requireId()]);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $byId = $this->statesById();
        self::assertEqualsCanonicalizing(
            [$favorite->requireId(), $kept->requireId(), $labelled->requireId()],
            array_keys($byId),
        );
        self::assertTrue($byId[$favorite->requireId()]['isFavorite']);
        self::assertFalse($byId[$favorite->requireId()]['isKept']);
        self::assertTrue($byId[$kept->requireId()]['isKept']);
        self::assertFalse($byId[$kept->requireId()]['isFavorite']);
        self::assertIsString($byId[$kept->requireId()]['keptAt']);
        self::assertNull($byId[$favorite->requireId()]['keptAt']);
        self::assertSame(['Read later'], $this->labelNamesOf($byId[$labelled->requireId()]));
        self::assertSame([], $this->labelNamesOf($byId[$favorite->requireId()]));
    }

    public function testNamesTheStoryOfAnEntry(): void
    {
        [$headers, $user] = $this->bearerAndUser('states-story@example.com');
        $subscription = $this->seedFeedWithEntries($user, 3);
        $member = $this->entryWithGuid($subscription, 'g1');
        $storyless = $this->entryWithGuid($subscription, 'g3');
        $story = (new TrendingFixtures($this->entityManager(), $user))->story(
            TrendingWindow::Day,
            '2026-07-02 00:00:00',
            $member,
            $this->entryWithGuid($subscription, 'g2'),
        );

        $this->postStates($headers, [$member->requireId(), $storyless->requireId()]);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $byId = $this->statesById();
        self::assertSame(['id' => $story->requireId(), 'entryCount' => 2], $byId[$member->requireId()]['story']);
        self::assertNull($byId[$storyless->requireId()]['story']);
    }

    public function testOmitsEntriesOfFeedsTheUserIsNotSubscribedTo(): void
    {
        [$headers, $user] = $this->bearerAndUser('states-own@example.com');
        $other = $this->factory()->create('states-other@example.com');
        $visible = $this->entryWithGuid($this->seedFeedWithEntries($user, 1), 'g1');
        $foreign = $this->entryWithGuid($this->seedFeedWithEntries($other, 1), 'g1');

        $this->postStates($headers, [$visible->requireId(), $foreign->requireId(), 999999]);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame([$visible->requireId()], array_keys($this->statesById()));
    }

    public function testRejectsAnEmptyListAndMoreThanMaxIds(): void
    {
        $headers = $this->bearerFor($this->factory()->create('states-cap@example.com'));

        $this->postStates($headers, []);
        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->postStates($headers, range(1, EntryStatesRequest::MAX_IDS + 1));
        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testRequiresAuthentication(): void
    {
        $this->client->request(
            'POST',
            '/api/entries/state',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"ids":[1]}',
        );

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /**
     * @param array{HTTP_AUTHORIZATION: string} $headers
     * @param list<int> $ids
     */
    private function postStates(array $headers, array $ids): void
    {
        $this->client->request(
            'POST',
            '/api/entries/state',
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['ids' => $ids], \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param array{HTTP_AUTHORIZATION: string} $headers
     * @param array<string, bool> $changes
     */
    private function patchState(array $headers, Entry $entry, array $changes): void
    {
        $this->client->request(
            'PATCH',
            '/api/entries/' . $entry->requireId() . '/state',
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($changes, \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
    }

    /** @return array<int, array<mixed>> */
    private function statesById(): array
    {
        $states = $this->payload($this->client)['states'];
        self::assertIsArray($states);

        $byId = [];
        foreach ($states as $state) {
            self::assertIsArray($state);
            self::assertIsInt($state['id']);
            $byId[$state['id']] = $state;
        }

        return $byId;
    }

    /**
     * @param array<mixed> $state
     *
     * @return list<mixed>
     */
    private function labelNamesOf(array $state): array
    {
        self::assertIsArray($state['labels']);

        return array_column($state['labels'], 'name');
    }

    private function entryWithGuid(Subscription $subscription, string $guid): Entry
    {
        $entry = $this->entityManager()->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed(), 'guid.value' => $guid]);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }
}
