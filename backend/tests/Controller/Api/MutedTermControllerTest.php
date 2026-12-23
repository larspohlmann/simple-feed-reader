<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\MutedTermEditor;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\MutesEntries;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class MutedTermControllerTest extends ApiTestCase
{
    use MutesEntries;

    private const string LIST = '/api/me/muted-terms';

    private EntityManagerInterface $entityManager;

    public function testAnonymousIsRejected(): void
    {
        $client = self::createClient();
        $client->request('GET', self::LIST);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testCreateListAndDelete(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-crud@example.com');
        $headers = $this->jsonBearerFor($user);
        $this->persistEntry($this->persistFeed('https://muted-crud.example/feed.xml'), 'Anything');

        $created = $this->send($client, 'POST', self::LIST, $headers, ['kind' => 'words', 'term' => ' (g+) ']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['term']);
        self::assertSame('(g+)', $created['term']['term']);
        self::assertSame('words', $created['term']['kind']);
        self::assertSame(0, $created['term']['mutedCount']);
        self::assertTrue($created['term']['backfilling']);
        $id = $created['term']['id'];
        self::assertIsInt($id);

        $listed = $this->send($client, 'GET', self::LIST, $headers);
        self::assertResponseIsSuccessful();
        self::assertSame(['terms' => [$created['term']]], $listed);

        $this->send($client, 'DELETE', self::LIST . '/' . $id, $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        self::assertSame(['terms' => []], $this->send($client, 'GET', self::LIST, $headers));
    }

    public function testListIsOldestFirst(): void
    {
        $client = $this->bootClient();
        $headers = $this->jsonBearerFor($this->factory()->create('muted-order@example.com'));
        foreach (['zulu', 'alpha'] as $term) {
            $this->send($client, 'POST', self::LIST, $headers, ['kind' => 'words', 'term' => $term]);
        }

        $listed = $this->send($client, 'GET', self::LIST, $headers);

        self::assertIsArray($listed['terms']);
        self::assertSame(['zulu', 'alpha'], array_column($listed['terms'], 'term'));
    }

    public function testDuplicateIsAConflict(): void
    {
        $client = $this->bootClient();
        $headers = $this->jsonBearerFor($this->factory()->create('muted-dupe@example.com'));
        $this->send($client, 'POST', self::LIST, $headers, ['kind' => 'words', 'term' => 'Bayern']);

        $conflict = $this->send($client, 'POST', self::LIST, $headers, ['kind' => 'words', 'term' => 'bayern']);

        $this->assertRejected($client, Response::HTTP_CONFLICT);
        self::assertSame('muted_term_taken', $conflict['type']);
    }

    public function testAnAccountTermIsStoredAsTyped(): void
    {
        $client = $this->bootClient();
        $headers = $this->jsonBearerFor($this->factory()->create('muted-account@example.com'));

        $created = $this->send(
            $client,
            'POST',
            self::LIST,
            $headers,
            ['kind' => 'account', 'term' => '@Jane@Mastodon.social'],
        );

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['term']);
        self::assertSame('@Jane@Mastodon.social', $created['term']['term']);
        $stored = $this->entityManager->getRepository(MutedTerm::class)
            ->findOneBy(['kind' => MutedTermKind::Account]);
        self::assertInstanceOf(MutedTerm::class, $stored);
        self::assertSame('jane@mastodon.social', $stored->getNormalizedTerm());
    }

    public function testATitleTermIsStoredAsTypedAndNormalisedLikeWords(): void
    {
        $client = $this->bootClient();
        $headers = $this->jsonBearerFor($this->factory()->create('muted-title@example.com'));

        $created = $this->send(
            $client,
            'POST',
            self::LIST,
            $headers,
            ['kind' => 'title', 'term' => ' Weekly  Roundup '],
        );

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['term']);
        self::assertSame('title', $created['term']['kind']);
        self::assertSame('Weekly  Roundup', $created['term']['term']);
        $stored = $this->entityManager->getRepository(MutedTerm::class)
            ->findOneBy(['kind' => MutedTermKind::Title]);
        self::assertInstanceOf(MutedTerm::class, $stored);
        self::assertSame('weekly roundup', $stored->getNormalizedTerm());
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('invalidTerms')]
    public function testInvalidTermsAreUnprocessable(array $payload, string $type): void
    {
        $client = $this->bootClient();
        $headers = $this->jsonBearerFor($this->factory()->create('muted-invalid@example.com'));

        $problem = $this->send($client, 'POST', self::LIST, $headers, $payload);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($type, $problem['type']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidTerms(): iterable
    {
        yield 'blank' => [['kind' => 'words', 'term' => '   '], 'validation_error'];
        yield 'too long' => [['kind' => 'words', 'term' => str_repeat('a', 101)], 'validation_error'];
        yield 'unknown kind' => [['kind' => 'regex', 'term' => 'x+'], 'validation_error'];
        yield 'not a handle' => [['kind' => 'account', 'term' => 'did:plc:x'], 'muted_term_not_a_handle'];
        yield 'too vague' => [['kind' => 'words', 'term' => 'a*'], 'muted_term_too_vague'];
        yield 'control character' => [['kind' => 'words', 'term' => "a\x07b"], 'invalid_muted_term'];
    }

    public function testTheTermBeyondTheLimitIsUnprocessable(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-limit@example.com');
        $headers = $this->jsonBearerFor($user);
        for ($index = 0; $index < MutedTermEditor::TERMS_PER_USER; ++$index) {
            $this->persistMutedTerm($user, MutedTermKind::Words, 'term' . $index);
        }

        $problem = $this->send($client, 'POST', self::LIST, $headers, ['kind' => 'words', 'term' => 'one more']);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('muted_term_limit_reached', $problem['type']);
    }

    public function testAnotherUsersTermIsNotFound(): void
    {
        $client = $this->bootClient();
        $owner = $this->factory()->create('muted-owner@example.com');
        $term = $this->persistMutedTerm($owner, MutedTermKind::Words, 'private');
        $headers = $this->jsonBearerFor($this->factory()->create('muted-thief@example.com'));

        $this->send($client, 'DELETE', self::LIST . '/' . $term->requireId(), $headers);

        $this->assertRejected($client, Response::HTTP_NOT_FOUND);
        self::assertNotNull($this->entityManager->getRepository(MutedTerm::class)->find($term->requireId()));
    }

    public function testATermWithoutFeedsInTheRequestMutesEverywhere(): void
    {
        $client = $this->bootClient();
        $headers = $this->jsonBearerFor($this->factory()->create('muted-everywhere@example.com'));

        $created = $this->send($client, 'POST', self::LIST, $headers, ['kind' => 'words', 'term' => 'Bayern']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['term']);
        self::assertTrue($created['term']['allFeeds']);
        self::assertSame([], $created['term']['subscriptionIds']);
    }

    public function testCreateOnChosenFeeds(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-chosen@example.com');
        $subscription = $this->subscribe($user, $this->persistFeed('https://muted-chosen.example/feed.xml'));
        $headers = $this->jsonBearerFor($user);

        $created = $this->send($client, 'POST', self::LIST, $headers, [
            'kind' => 'words',
            'term' => 'Bayern',
            'allFeeds' => false,
            'subscriptionIds' => [$subscription->requireId()],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['term']);
        self::assertFalse($created['term']['allFeeds']);
        self::assertSame([$subscription->requireId()], $created['term']['subscriptionIds']);
        self::assertSame(['terms' => [$created['term']]], $this->send($client, 'GET', self::LIST, $headers));
    }

    public function testARestrictedTermIsMatchedWhenItIsAdded(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-at-once@example.com');
        $feed = $this->persistFeed('https://muted-at-once.example/feed.xml');
        $subscription = $this->subscribe($user, $feed);
        $this->persistEntry($feed, '(g+) x');

        $created = $this->send($client, 'POST', self::LIST, $this->jsonBearerFor($user), [
            'kind' => 'words',
            'term' => '(g+)',
            'allFeeds' => false,
            'subscriptionIds' => [$subscription->requireId()],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['term']);
        self::assertFalse($created['term']['backfilling']);
        self::assertSame(1, $created['term']['mutedCount']);
    }

    public function testAnAddedFeedIsMatchedWhenItIsSaved(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-widened@example.com');
        $chosen = $this->persistFeed('https://muted-chosen-first.example/feed.xml');
        $added = $this->persistFeed('https://muted-added.example/feed.xml');
        $subscriptionIds = [
            $this->subscribe($user, $chosen)->requireId(),
            $this->subscribe($user, $added)->requireId(),
        ];
        $term = $this->persistRestrictedTerm($user, MutedTermKind::Words, '(g+)', $chosen);
        $this->muteEntry($user, $this->persistEntry($chosen, '(g+) here'), $term);
        $this->persistEntry($added, '(g+) there');

        $changed = $this->send($client, 'PATCH', self::LIST . '/' . $term->requireId(), $this->jsonBearerFor($user), [
            'allFeeds' => false,
            'subscriptionIds' => $subscriptionIds,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertIsArray($changed['term']);
        self::assertFalse($changed['term']['backfilling']);
        self::assertSame(2, $changed['term']['mutedCount']);
    }

    public function testChangingTheFeedsAnswersWithTheTermAndItsCount(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-change@example.com');
        $kept = $this->persistFeed('https://muted-kept.example/feed.xml');
        $dropped = $this->persistFeed('https://muted-dropped.example/feed.xml');
        $keptSubscription = $this->subscribe($user, $kept);
        $this->subscribe($user, $dropped);
        $term = $this->persistRestrictedTerm($user, MutedTermKind::Words, 'election', $kept, $dropped);
        foreach ([$kept, $dropped] as $feed) {
            $this->muteEntry($user, $this->persistEntry($feed, 'Election night'), $term);
        }

        $changed = $this->send($client, 'PATCH', self::LIST . '/' . $term->requireId(), $this->jsonBearerFor($user), [
            'allFeeds' => false,
            'subscriptionIds' => [$keptSubscription->requireId()],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertIsArray($changed['term']);
        self::assertSame($term->requireId(), $changed['term']['id']);
        self::assertSame([$keptSubscription->requireId()], $changed['term']['subscriptionIds']);
        self::assertSame(1, $changed['term']['mutedCount']);
    }

    public function testChangedFeedsAreAnsweredLowestIdFirst(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-sorted@example.com');
        $earlier = $this->persistFeed('https://muted-earlier.example/feed.xml');
        $later = $this->persistFeed('https://muted-later.example/feed.xml');
        $ids = [
            $this->subscribe($user, $earlier)->requireId(),
            $this->subscribe($user, $later)->requireId(),
        ];
        $term = $this->persistRestrictedTerm($user, MutedTermKind::Words, 'election', $later);

        $changed = $this->send($client, 'PATCH', self::LIST . '/' . $term->requireId(), $this->jsonBearerFor($user), [
            'allFeeds' => false,
            'subscriptionIds' => $ids,
        ]);

        self::assertIsArray($changed['term']);
        self::assertSame($ids, $changed['term']['subscriptionIds']);
    }

    /** @param array<string, bool> $allFeeds */
    #[DataProvider('contradictoryNewChoices')]
    public function testAContradictoryChoiceIsUnprocessableOnCreate(array $allFeeds, bool $namesAFeed): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-contradiction@example.com');
        $subscription = $this->subscribe($user, $this->persistFeed('https://muted-either.example/feed.xml'));
        $headers = $this->jsonBearerFor($user);

        $this->send($client, 'POST', self::LIST, $headers, [
            'kind' => 'words',
            'term' => 'Bayern',
            'subscriptionIds' => $namesAFeed ? [$subscription->requireId()] : [],
        ] + $allFeeds);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['terms' => []], $this->send($client, 'GET', self::LIST, $headers));
    }

    /** @param array<string, bool> $allFeeds */
    #[DataProvider('contradictoryChoices')]
    public function testAContradictoryChoiceIsUnprocessableOnChange(array $allFeeds, bool $namesAFeed): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-contradiction@example.com');
        [$term, $subscriptionId] = $this->persistTermOnOneFeed($user);

        $this->send($client, 'PATCH', self::LIST . '/' . $term->requireId(), $this->jsonBearerFor($user), [
            'subscriptionIds' => $namesAFeed ? [$subscriptionId] : [],
        ] + $allFeeds);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertStillOnFeed($term, $subscriptionId);
    }

    /** @return iterable<string, array{array<string, bool>, bool}> */
    public static function contradictoryChoices(): iterable
    {
        yield 'no feed chosen' => [['allFeeds' => false], false];
        yield 'all feeds and one' => [['allFeeds' => true], true];
    }

    /** @return iterable<string, array{array<string, bool>, bool}> */
    public static function contradictoryNewChoices(): iterable
    {
        yield from self::contradictoryChoices();
        yield 'one feed without allFeeds' => [[], true];
    }

    /** @param array<string, mixed> $allFeeds */
    #[DataProvider('unreadableAllFeeds')]
    public function testAMissingAllFeedsCannotWidenATerm(array $allFeeds, bool $namesAFeed): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-missing@example.com');
        [$term, $subscriptionId] = $this->persistTermOnOneFeed($user);
        $payload = $namesAFeed ? $allFeeds + ['subscriptionIds' => [$subscriptionId]] : $allFeeds;

        $uri = self::LIST . '/' . $term->requireId();
        $problem = $this->send($client, 'PATCH', $uri, $this->jsonBearerFor($user), (object) $payload);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('validation_error', $problem['type']);
        $this->assertStillOnFeed($term, $subscriptionId);
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function unreadableAllFeeds(): iterable
    {
        yield 'missing, with a feed' => [[], true];
        yield 'empty body' => [[], false];
        yield 'null' => [['allFeeds' => null], true];
        yield 'the string false' => [['allFeeds' => 'false'], true];
        yield 'zero' => [['allFeeds' => 0], true];
    }

    /** @param 'foreign'|'unknown'|'repeated' $choice */
    #[DataProvider('feedsThatCannotBeChosen')]
    public function testFeedsThatAreNotTheUsersOwnAreUnprocessableOnChange(string $choice): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-own@example.com');
        [$term, $subscriptionId] = $this->persistTermOnOneFeed($user);

        $uri = self::LIST . '/' . $term->requireId();
        $problem = $this->send($client, 'PATCH', $uri, $this->jsonBearerFor($user), [
            'allFeeds' => false,
            'subscriptionIds' => $this->buildRefusedChoice($choice, $subscriptionId),
        ]);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('muted_term_unknown_feed', $problem['type']);
        $this->assertStillOnFeed($term, $subscriptionId);
    }

    /** @param 'foreign'|'unknown'|'repeated' $choice */
    #[DataProvider('feedsThatCannotBeChosen')]
    public function testFeedsThatAreNotTheUsersOwnAreUnprocessableOnCreate(string $choice): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-own-new@example.com');
        $subscription = $this->subscribe($user, $this->persistFeed('https://muted-mine.example/feed.xml'));
        $headers = $this->jsonBearerFor($user);

        $problem = $this->send($client, 'POST', self::LIST, $headers, [
            'kind' => 'words',
            'term' => 'Bayern',
            'allFeeds' => false,
            'subscriptionIds' => $this->buildRefusedChoice($choice, $subscription->requireId()),
        ]);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('muted_term_unknown_feed', $problem['type']);
        self::assertSame(['terms' => []], $this->send($client, 'GET', self::LIST, $headers));
    }

    /** @return iterable<string, array{string}> */
    public static function feedsThatCannotBeChosen(): iterable
    {
        yield 'foreign' => ['foreign'];
        yield 'unknown' => ['unknown'];
        yield 'repeated' => ['repeated'];
    }

    public function testAnotherUsersTermCannotBeChanged(): void
    {
        $client = $this->bootClient();
        [$term, $subscriptionId] = $this->persistTermOnOneFeed($this->factory()->create('muted-mine@example.com'));
        $headers = $this->jsonBearerFor($this->factory()->create('muted-intruder@example.com'));

        $this->send($client, 'PATCH', self::LIST . '/' . $term->requireId(), $headers, [
            'allFeeds' => true,
            'subscriptionIds' => [],
        ]);

        $this->assertRejected($client, Response::HTTP_NOT_FOUND);
        $this->assertStillOnFeed($term, $subscriptionId);
    }

    public function testMutedCountCountsHiddenEntries(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-count@example.com');
        $feed = $this->persistFeed('https://muted-count.example/feed.xml');
        $this->subscribe($user, $feed);
        $term = $this->persistMutedTerm($user, MutedTermKind::Words, 'election');
        $idle = $this->persistMutedTerm($user, MutedTermKind::Words, 'idle');
        foreach (['One', 'Two'] as $title) {
            $this->muteEntry($user, $this->persistEntry($feed, $title), $term);
        }

        $listed = $this->send($client, 'GET', self::LIST, $this->jsonBearerFor($user));

        self::assertIsArray($listed['terms']);
        self::assertSame(
            [$term->requireId() => 2, $idle->requireId() => 0],
            array_column($listed['terms'], 'mutedCount', 'id'),
        );
    }

    /**
     * @param 'foreign'|'unknown'|'repeated' $choice
     *
     * @return list<int>
     */
    private function buildRefusedChoice(string $choice, int $ownId): array
    {
        $foreignId = $this->subscribe(
            $this->factory()->create('muted-other@example.com'),
            $this->persistFeed('https://muted-foreign.example/feed.xml'),
        )->requireId();

        return match ($choice) {
            'foreign' => [$ownId, $foreignId],
            'unknown' => [$ownId, $foreignId + 1000],
            'repeated' => [$ownId, $ownId],
        };
    }

    /** @return array{MutedTerm, int} the term and the one subscription it is restricted to */
    private function persistTermOnOneFeed(User $user): array
    {
        $feed = $this->persistFeed('https://muted-one.example/feed.xml');
        $subscription = $this->subscribe($user, $feed);
        $term = $this->persistRestrictedTerm($user, MutedTermKind::Words, 'election', $feed);

        return [$term, $subscription->requireId()];
    }

    private function assertStillOnFeed(MutedTerm $term, int $subscriptionId): void
    {
        $this->entityManager->clear();
        $stored = $this->entityManager->find(MutedTerm::class, $term->requireId());
        self::assertInstanceOf(MutedTerm::class, $stored);
        self::assertFalse($stored->isForAllFeeds());
        self::assertSame(
            [$subscriptionId],
            array_map(
                static fn (Subscription $subscription): int => $subscription->requireId(),
                $stored->getSubscriptions(),
            ),
        );
    }

    private function bootClient(): KernelBrowser
    {
        $client = self::createClient();
        $this->entityManager = $this->entityManager();

        return $client;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|object|null $payload
     *
     * @return array<mixed>
     */
    private function send(
        KernelBrowser $client,
        string $method,
        string $uri,
        array $headers,
        array|object|null $payload = null,
    ): array {
        $client->request(
            $method,
            $uri,
            server: $headers,
            content: null === $payload ? null : json_encode($payload, \JSON_THROW_ON_ERROR),
        );
        $content = (string) $client->getResponse()->getContent();
        if ('' === $content) {
            return [];
        }
        $body = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
