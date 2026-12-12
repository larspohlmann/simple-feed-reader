<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Tests\Support\ApiTestCase;
use App\Tests\Support\RecommendationRunFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * @phpstan-type State array{
 *     enabled: bool,
 *     connectionId: ?int,
 *     connection: ?array{id: int},
 *     candidates: list<array{id: int}>,
 *     availability: array{available: bool, model: ?string},
 * }
 */
final class SummarySettingsControllerTest extends ApiTestCase
{
    private const string URI = '/api/me/ai/summaries';

    public function testTheDefaultsShowSummariesOnAndTheActiveConnection(): void
    {
        $client = static::createClient();
        [$headers, $user] = $this->bearerAndUser('summary-show@example.test');
        $active = $this->fixtures()->seedReadyAiSettingsFor($user, 'qwen3-14b');

        $client->request('GET', self::URI, server: $headers);

        self::assertResponseIsSuccessful();
        $state = $this->state($client);
        self::assertTrue($state['enabled']);
        self::assertNull($state['connectionId']);
        self::assertSame($active->getId(), $state['connection']['id'] ?? null);
        self::assertSame([$active->getId()], array_column($state['candidates'], 'id'));
    }

    public function testSwitchingSummariesOffIsKept(): void
    {
        $client = static::createClient();
        [$headers, $user] = $this->bearerAndUser('summary-off@example.test');
        $this->fixtures()->seedReadyAiSettingsFor($user, 'qwen3-14b');

        $this->put($client, $headers, ['enabled' => false, 'connectionId' => null]);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->state($client)['enabled']);
        $client->request('GET', self::URI, server: $headers);
        self::assertFalse($this->state($client)['enabled']);
    }

    public function testSavingAPick(): void
    {
        $client = static::createClient();
        [$headers, $user] = $this->bearerAndUser('summary-save@example.test');
        $this->fixtures()->seedReadyAiSettingsFor($user, 'qwen3-14b');
        $other = $this->fixtures()->seedInactiveAiSettingsFor($user, 'gpt-4o');

        $this->put($client, $headers, ['enabled' => true, 'connectionId' => $other->getId()]);

        self::assertResponseIsSuccessful();
        $saved = $this->state($client);
        self::assertSame($other->getId(), $saved['connectionId']);
        self::assertSame($other->getId(), $saved['connection']['id'] ?? null);
        $client->request('GET', self::URI, server: $headers);
        self::assertSame($saved, $this->state($client));
    }

    public function testAScoringPickIsRejected(): void
    {
        $client = static::createClient();
        [$headers, $user] = $this->bearerAndUser('summary-scoring@example.test');
        $scoring = $this->fixtures()->seedReadyScoringSettings($user);

        $this->put($client, $headers, ['enabled' => true, 'connectionId' => $scoring->getId()]);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('summary_connection_rejected', $this->payload($client)['type']);
    }

    public function testAnotherAccountsConnectionIsNotFound(): void
    {
        $client = static::createClient();
        $headers = $this->bearerFor($this->factory()->create('summary-owner@example.test'));
        $stranger = $this->factory()->create('summary-stranger@example.test');
        $theirs = $this->fixtures()->seedReadyAiSettingsFor($stranger, 'gpt-4o');

        $this->put($client, $headers, ['enabled' => true, 'connectionId' => $theirs->getId()]);

        $this->assertRejected($client, Response::HTTP_NOT_FOUND);
    }

    public function testANonPositiveConnectionIdIsAValidationError(): void
    {
        $client = static::createClient();
        $headers = $this->bearerFor($this->factory()->create('summary-invalid@example.test'));

        $this->put($client, $headers, ['enabled' => true, 'connectionId' => 0]);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testEveryRouteNeedsAToken(): void
    {
        $client = static::createClient();

        $client->request('GET', self::URI);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testMeReportsSummariesAvailableUntilTheyAreSwitchedOff(): void
    {
        $client = static::createClient();
        [$headers, $user] = $this->bearerAndUser('summary-me@example.test');
        $this->fixtures()->seedReadyAiSettingsFor($user, 'qwen3-14b');

        self::assertSame(
            ['available' => true, 'model' => 'qwen3-14b'],
            $this->meSummaries($client, $headers),
        );

        $this->put($client, $headers, ['enabled' => false, 'connectionId' => null]);

        self::assertSame(['available' => false, 'model' => null], $this->meSummaries($client, $headers));
    }

    public function testTheSettingsAnswerWhetherSummariesCanBeWrittenAsMeDoes(): void
    {
        $client = static::createClient();
        [$headers, $user] = $this->bearerAndUser('summary-availability@example.test');
        $this->fixtures()->seedReadyAiSettingsFor($user, 'qwen3-14b');

        $client->request('GET', self::URI, server: $headers);
        self::assertSame(['available' => true, 'model' => 'qwen3-14b'], $this->state($client)['availability']);

        $this->put($client, $headers, ['enabled' => false, 'connectionId' => null]);
        self::assertSame(['available' => false, 'model' => null], $this->state($client)['availability']);
        self::assertSame(['available' => false, 'model' => null], $this->meSummaries($client, $headers));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function meSummaries(KernelBrowser $client, array $headers): array
    {
        $client->request('GET', '/api/me', server: $headers);
        $me = $this->payload($client);
        self::assertIsArray($me['ai']);
        $summaries = $me['ai']['summaries'];
        self::assertIsArray($summaries);

        /** @var array<string, mixed> $summaries */
        return $summaries;
    }

    /** @return State */
    private function state(KernelBrowser $client): array
    {
        /** @var State $state */
        $state = $this->payload($client);

        return $state;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $body
     */
    private function put(KernelBrowser $client, array $headers, array $body): void
    {
        $client->request(
            'PUT',
            self::URI,
            server: array_merge($headers, ['CONTENT_TYPE' => 'application/json']),
            content: json_encode($body, \JSON_THROW_ON_ERROR),
        );
    }

    private function fixtures(): RecommendationRunFixtures
    {
        return RecommendationRunFixtures::fromContainer(self::getContainer());
    }
}
