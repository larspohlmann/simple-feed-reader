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

    public function testMutedCountCountsHiddenEntries(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-count@example.com');
        $feed = $this->persistFeed('https://muted-count.example/feed.xml');
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01')));
        $this->entityManager->flush();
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

    private function bootClient(): KernelBrowser
    {
        $client = self::createClient();
        $this->entityManager = $this->entityManager();

        return $client;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $payload
     *
     * @return array<mixed>
     */
    private function send(
        KernelBrowser $client,
        string $method,
        string $uri,
        array $headers,
        ?array $payload = null,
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
