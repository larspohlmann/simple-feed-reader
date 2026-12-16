<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\ProfileRun;
use App\Entity\RecommendationRun;
use App\Entity\StoryAiRun;
use App\Entity\SummaryRun;
use App\Entity\User;
use App\Enum\ProfileRunTrigger;
use App\Enum\RecommendationEngineKind;
use App\Enum\StoryAiTask;
use App\Repository\RecommendationRunHistoryRepository;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\OpenedPages;
use App\Tests\Support\RecommendationRunFixtures;

/** A second account's runs must never leak into the month summaries, the newest month's runs or the total. */
final class RecommendationRunHistoryControllerTest extends ApiTestCase
{
    private const string HISTORY_ROUTE = '/api/recommendations/runs/history';

    private function fixtures(): RecommendationRunFixtures
    {
        return RecommendationRunFixtures::fromContainer(self::getContainer());
    }

    public function testOverviewAnswersWithTheAccountsMonthLatestRunsAndTheAllTimeTotal(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-mine@example.test');
        $otherUser = $this->factory()->create('run-history-theirs@example.test');

        $older = $this->fixtures()->createRun($user);
        $older->stampProvider('openrouter.ai', 'x-ai/grok-4-fast');
        $older->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $older->recordBatchWinners([]);
        $older->complete(new \DateTimeImmutable('2026-08-16 09:00:10'));
        $this->entityManager()->flush();
        $this->fixtures()->priceRun($older, 1_000);

        // priceRun() clears the identity map, so $older and $user must be
        // re-fetched before they are used as Doctrine associations again.
        $user = $this->entityManager()->getRepository(User::class)->find($user->getId());
        self::assertInstanceOf(User::class, $user);

        $newer = $this->fixtures()->createRun($user);
        $newer->stampProvider('openrouter.ai', 'x-ai/grok-4-fast');
        $newer->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $newer->recordBatchWinners([]);
        $newer->complete(new \DateTimeImmutable('2026-08-16 09:05:10'));
        $this->entityManager()->flush();
        $this->fixtures()->priceRun($newer, 2_000);

        $otherUser = $this->entityManager()->getRepository(User::class)->find($otherUser->getId());
        self::assertInstanceOf(User::class, $otherUser);
        $theirRun = $this->fixtures()->createRun($otherUser);
        $theirRun->stampProvider('example.test', 'their-model');
        $theirRun->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $theirRun->recordBatchWinners([]);
        $theirRun->complete(new \DateTimeImmutable('2026-08-16 09:05:10'));
        $this->entityManager()->flush();
        $this->fixtures()->priceRun($theirRun, 9_999);

        $client->request('GET', self::HISTORY_ROUTE, server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        self::assertSame(3_000, $payload['totalCostNanoCredits']);
        self::assertSame(
            [['month' => '2026-08', 'runCount' => 2, 'costNanoCredits' => 3_000]],
            $payload['months'],
        );
        /** @var array<string, mixed> $latest */
        $latest = $payload['latest'];
        self::assertSame('2026-08', $latest['month']);
        self::assertNull($latest['nextCursor']);
        /** @var list<array<string, mixed>> $runs */
        $runs = $latest['runs'];
        self::assertCount(2, $runs);
        self::assertSame($newer->getId(), $runs[0]['id']);
        self::assertSame($older->getId(), $runs[1]['id']);
        self::assertSame('openrouter.ai', $runs[0]['providerHost']);
        self::assertSame(2_000, $runs[0]['costNanoCredits']);
        self::assertSame(1_000, $runs[1]['costNanoCredits']);
    }

    /**
     * The newest month's page stops at RecommendationRunHistoryRepository::HISTORY_LIMIT; the all-time total does
     * not. Seeded through persistRunAt(), not createRun(), whose shared date other suites may change.
     */
    public function testCapsTheNewestMonthAtTheLimitKeepingTheNewestRunsAndReportsANextCursor(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-cap@example.test');

        $runCount = RecommendationRunHistoryRepository::HISTORY_LIMIT + 1;
        $seededRuns = [];
        $fixtures = $this->fixtures();
        for ($minute = 0; $minute < $runCount; $minute++) {
            $createdAt = new \DateTimeImmutable(sprintf('2026-08-01 00:%02d:00', $minute));
            $seededRuns[] = $fixtures->persistRunAt($user, $createdAt);
        }
        $seededIds = array_map(static fn (RecommendationRun $run): ?int => $run->getId(), $seededRuns);

        $client->request('GET', self::HISTORY_ROUTE, server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        /** @var array<string, mixed> $latest */
        $latest = $payload['latest'];
        /** @var list<array<string, mixed>> $returnedRuns */
        $returnedRuns = $latest['runs'];
        self::assertCount(RecommendationRunHistoryRepository::HISTORY_LIMIT, $returnedRuns);
        // Newest first, with the single oldest seeded run dropped by the cap.
        self::assertSame(array_reverse(\array_slice($seededIds, 1)), array_column($returnedRuns, 'id'));
        $expectedCursor = sprintf('%d-for_you-%d', $seededRuns[1]->getCreatedAt()->getTimestamp(), $seededIds[1]);
        self::assertSame($expectedCursor, $latest['nextCursor']);

        $client->request('GET', self::HISTORY_ROUTE . '/2026-08?before=' . $expectedCursor, server: $headers);

        self::assertResponseIsSuccessful();
        $nextPage = $this->payload($client);
        /** @var list<array<string, mixed>> $nextPageRuns */
        $nextPageRuns = $nextPage['runs'];
        self::assertSame([$seededIds[0]], array_column($nextPageRuns, 'id'));
        self::assertNull($nextPage['nextCursor']);
    }

    /**
     * resume() keeps the failed attempt's completedAt, so the endpoint reports neither that time nor a duration:
     * beside a RUNNING badge they would measure a dead attempt.
     */
    public function testAResumedRunReportsNeitherACompletionTimeNorADuration(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-resumed@example.test');

        $run = $this->fixtures()->createRun($user);
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->fail('that provider did not answer', new \DateTimeImmutable('2026-08-08 10:00:47'));
        $run->resume();
        $this->entityManager()->flush();
        // The column keeps the failed attempt's stamp; only the payload hides
        // it. Asserted here so a future "fix" in the entity is caught as the
        // behaviour change it would be.
        self::assertNotNull($run->getCompletedAt());

        $client->request('GET', self::HISTORY_ROUTE, server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        /** @var array<string, mixed> $latest */
        $latest = $payload['latest'];
        /** @var list<array<string, mixed>> $runs */
        $runs = $latest['runs'];
        self::assertSame('running', $runs[0]['status']);
        self::assertNull($runs[0]['completedAt']);
        self::assertNull($runs[0]['durationSeconds']);
    }

    public function testAnAccountThatNeverRanGetsAnEmptyOverviewAndNoTotal(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('run-history-empty@example.test'));

        $client->request('GET', self::HISTORY_ROUTE, server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        self::assertSame([], $payload['months']);
        self::assertNull($payload['latest']);
        self::assertNull($payload['totalCostNanoCredits']);
    }

    public function testRefusesAnAnonymousRequest(): void
    {
        $client = self::createClient();

        $client->request('GET', self::HISTORY_ROUTE);

        self::assertResponseStatusCodeSame(401);
    }

    /** Both months fall in 2026, so this cannot rule out a wall-clock `latest`; the years-in-the-past case does. */
    public function testRunsInTwoDifferentMonthsProduceTwoMonthEntriesWithLatestTheNewerOne(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-two-months@example.test');

        $julyOne = $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-07-10 09:00:00'));
        $julyTwo = $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-07-20 09:00:00'));
        $this->fixtures()->priceRun($julyOne, 500);
        $this->fixtures()->priceRun($julyTwo, 700);

        $user = $this->entityManager()->getRepository(User::class)->find($user->getId());
        self::assertInstanceOf(User::class, $user);
        $august = $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-08-05 09:00:00'));
        $this->fixtures()->priceRun($august, 1_200);

        $client->request('GET', self::HISTORY_ROUTE, server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        self::assertSame(
            [
                ['month' => '2026-08', 'runCount' => 1, 'costNanoCredits' => 1_200],
                ['month' => '2026-07', 'runCount' => 2, 'costNanoCredits' => 1_200],
            ],
            $payload['months'],
        );
        /** @var array<string, mixed> $latest */
        $latest = $payload['latest'];
        self::assertSame('2026-08', $latest['month']);
        /** @var list<array<string, mixed>> $latestRuns */
        $latestRuns = $latest['runs'];
        self::assertSame([$august->getId()], array_column($latestRuns, 'id'));
    }

    /**
     * `latest` is the newest month that has runs, not the server clock's month: 2024-03 can never be "now", so a
     * wall-clock implementation answers with the empty current month and fails.
     */
    public function testLatestOpensOnTheNewestMonthWithRunsEvenYearsInThePast(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-past-month@example.test');

        $only = $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2024-03-14 09:00:00'));

        $client->request('GET', self::HISTORY_ROUTE, server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        self::assertSame(
            [['month' => '2024-03', 'runCount' => 1, 'costNanoCredits' => null]],
            $payload['months'],
        );
        /** @var array<string, mixed> $latest */
        $latest = $payload['latest'];
        self::assertSame('2024-03', $latest['month']);
        /** @var list<array<string, mixed>> $latestRuns */
        $latestRuns = $latest['runs'];
        self::assertSame([$only->getId()], array_column($latestRuns, 'id'));
    }

    public function testTheMonthRouteReturnsOnlyThatMonthsRuns(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-month-route@example.test');

        $july = $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-07-12 09:00:00'));
        $user = $this->entityManager()->getRepository(User::class)->find($user->getId());
        self::assertInstanceOf(User::class, $user);
        $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-08-12 09:00:00'));

        $client->request('GET', self::HISTORY_ROUTE . '/2026-07', server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        self::assertSame('2026-07', $payload['month']);
        /** @var list<array<string, mixed>> $runs */
        $runs = $payload['runs'];
        self::assertSame([$july->getId()], array_column($runs, 'id'));
        self::assertNull($payload['nextCursor']);
    }

    public function testAMonthOutsideTheRouteRequirementIs404(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('run-history-bad-month@example.test'));

        $client->request('GET', self::HISTORY_ROUTE . '/2026-13', server: $headers);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * ViewerTimeZoneModel fails soft on an identifier the server's tzdata does not
     * know -- this is a display preference, not a security boundary -- so the
     * request still answers 200, bucketed as if in UTC.
     */
    public function testAnUnrecognisedTimezoneStillAnswersOkBucketedInUtc(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-bad-tz@example.test');

        $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-08-12 09:00:00'));

        $client->request('GET', self::HISTORY_ROUTE . '?tz=Not/AZone', server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        /** @var array<string, mixed> $latest */
        $latest = $payload['latest'];
        self::assertSame('2026-08', $latest['month']);
    }

    /**
     * `?before=` pages backwards within a month, the same keyset the
     * repository proves in isolation -- pinned again here through the route,
     * where the query parameter is parsed.
     */
    public function testBeforeCursorPagesWithinAMonth(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-cursor@example.test');

        $oldest = $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-08-01 09:00:00'));
        $user = $this->entityManager()->getRepository(User::class)->find($user->getId());
        self::assertInstanceOf(User::class, $user);
        $middle = $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-08-02 09:00:00'));
        $user = $this->entityManager()->getRepository(User::class)->find($user->getId());
        self::assertInstanceOf(User::class, $user);
        $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-08-03 09:00:00'));

        $client->request(
            'GET',
            self::HISTORY_ROUTE . '/2026-08?before='
            . sprintf('%d-for_you-%d', $middle->getCreatedAt()->getTimestamp(), $middle->requireId()),
            server: $headers,
        );

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        /** @var list<array<string, mixed>> $runs */
        $runs = $payload['runs'];
        self::assertSame([$oldest->getId()], array_column($runs, 'id'));
        self::assertNull($payload['nextCursor']);
    }

    public function testOverviewListsEveryKind(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-kinds@example.test');
        $this->seedOneRunOfEveryKind($user);

        $client->request('GET', self::HISTORY_ROUTE, server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        /** @var array<string, mixed> $latest */
        $latest = $payload['latest'];
        /** @var list<array<string, mixed>> $runs */
        $runs = $latest['runs'];
        self::assertSame(['story', 'profile', 'for_you'], array_column($runs, 'kind'));
        self::assertNull($runs[0]['status']);
        self::assertSame(1_230, $payload['totalCostNanoCredits']);
    }

    public function testASummaryRunListsWithItsKindAndCost(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-summary@example.test');
        $this->seedOneRunOfEveryKind($user);
        $summaryRun = $this->persistSummaryRunAt($user, new \DateTimeImmutable('2026-08-03 10:03:00'));
        $this->priceRow('summary_run', $summaryRun->requireId(), 5);

        $client->request('GET', self::HISTORY_ROUTE, server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        /** @var array<string, mixed> $latest */
        $latest = $payload['latest'];
        /** @var list<array<string, mixed>> $runs */
        $runs = $latest['runs'];
        self::assertSame(['summary', 'story', 'profile', 'for_you'], array_column($runs, 'kind'));
        self::assertSame($summaryRun->getId(), $runs[0]['id']);
        self::assertSame(5, $runs[0]['costNanoCredits']);
        self::assertNull($runs[0]['status']);
        self::assertSame(1_235, $payload['totalCostNanoCredits']);
        /** @var list<array<string, mixed>> $months */
        $months = $payload['months'];
        self::assertSame(4, $months[0]['runCount']);
        self::assertSame(1_235, $months[0]['costNanoCredits']);
    }

    public function testSummaryFilterReturnsOnlySummaryRuns(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-summary-filter@example.test');
        $this->seedOneRunOfEveryKind($user);
        $summaryRun = $this->persistSummaryRunAt($user, new \DateTimeImmutable('2026-08-03 10:03:00'));
        $this->priceRow('summary_run', $summaryRun->requireId(), 5);

        $client->request('GET', self::HISTORY_ROUTE . '?kind=summary', server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        /** @var list<array<string, mixed>> $months */
        $months = $payload['months'];
        self::assertSame(1, $months[0]['runCount']);
        self::assertSame(5, $months[0]['costNanoCredits']);
        /** @var array<string, mixed> $latest */
        $latest = $payload['latest'];
        /** @var list<array<string, mixed>> $runs */
        $runs = $latest['runs'];
        self::assertSame(['summary'], array_column($runs, 'kind'));
    }

    public function testRunsOfOneSecondPageAcrossAllFourKinds(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-summary-tie@example.test');
        $createdAt = new \DateTimeImmutable('2026-08-03 10:00:00');
        $this->persistSummaryRunAt($user, $createdAt);
        $this->persistStoryRunAt($user, $createdAt);

        $client->request('GET', self::HISTORY_ROUTE . '/2026-08', server: $headers);

        self::assertResponseIsSuccessful();
        /** @var list<array<string, mixed>> $runs */
        $runs = $this->payload($client)['runs'];
        self::assertSame(['story', 'summary'], array_column($runs, 'kind'));
    }

    public function testKindFilterNarrowsMonthsAndRows(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-kind-filter@example.test');
        $this->seedOneRunOfEveryKind($user);

        $client->request('GET', self::HISTORY_ROUTE . '?kind=story', server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        /** @var list<array<string, mixed>> $months */
        $months = $payload['months'];
        self::assertSame(1, $months[0]['runCount']);
        self::assertSame(30, $months[0]['costNanoCredits']);
        /** @var array<string, mixed> $latest */
        $latest = $payload['latest'];
        /** @var list<array<string, mixed>> $runs */
        $runs = $latest['runs'];
        self::assertSame(['story'], array_column($runs, 'kind'));
        self::assertSame(1_230, $payload['totalCostNanoCredits']);

        $client->request('GET', self::HISTORY_ROUTE . '/2026-08?kind=profile', server: $headers);

        /** @var list<array<string, mixed>> $profileRuns */
        $profileRuns = $this->payload($client)['runs'];
        self::assertSame(['profile'], array_column($profileRuns, 'kind'));
    }

    public function testKindFilterWithoutRunsKeepsTotal(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-kind-empty@example.test');
        $forYouRun = $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-08-03 10:00:00'));
        $this->priceRow('recommendation_run', $forYouRun->requireId(), 1_000);

        $client->request('GET', self::HISTORY_ROUTE . '?kind=story', server: $headers);

        self::assertResponseIsSuccessful();
        $payload = $this->payload($client);
        self::assertSame([], $payload['months']);
        self::assertNull($payload['latest']);
        self::assertSame(1_000, $payload['totalCostNanoCredits']);
    }

    public function testAnUnknownKindMeansEveryKind(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-kind-unknown@example.test');
        $this->seedOneRunOfEveryKind($user);

        $client->request('GET', self::HISTORY_ROUTE . '?kind=bogus', server: $headers);

        self::assertResponseIsSuccessful();
        /** @var list<array<string, mixed>> $months */
        $months = $this->payload($client)['months'];
        self::assertSame(3, $months[0]['runCount']);
    }

    public function testMonthPagesWithStringCursor(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-string-cursor@example.test');
        $createdAt = new \DateTimeImmutable('2026-08-03 10:00:00');
        for ($index = 0; $index < RecommendationRunHistoryRepository::HISTORY_LIMIT + 1; $index++) {
            $this->persistStoryRunAt($user, $createdAt);
        }

        $client->request('GET', self::HISTORY_ROUTE . '/2026-08', server: $headers);

        $firstPage = $this->payload($client);
        self::assertIsString($firstPage['nextCursor']);

        $client->request(
            'GET',
            self::HISTORY_ROUTE . '/2026-08?before=' . $firstPage['nextCursor'],
            server: $headers,
        );

        self::assertResponseIsSuccessful();
        /** @var list<array<string, mixed>> $secondRuns */
        $secondRuns = $this->payload($client)['runs'];
        self::assertCount(1, $secondRuns);
    }

    public function testMonthWithMalformedCursorAnswersFirstPage(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('run-history-bad-cursor@example.test');
        $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-08-03 10:00:00'));

        $client->request('GET', self::HISTORY_ROUTE . '/2026-08?before=42', server: $headers);

        self::assertResponseIsSuccessful();
        /** @var list<array<string, mixed>> $runs */
        $runs = $this->payload($client)['runs'];
        self::assertCount(1, $runs);
    }

    private function seedOneRunOfEveryKind(User $user): void
    {
        $forYouRun = $this->fixtures()->persistRunAt($user, new \DateTimeImmutable('2026-08-03 10:00:00'));
        $profileRun = new ProfileRun($user, ProfileRunTrigger::Manual, new \DateTimeImmutable('2026-08-03 10:01:00'));
        $this->entityManager()->persist($profileRun);
        $storyRun = $this->persistStoryRunAt($user, new \DateTimeImmutable('2026-08-03 10:02:00'));
        $this->entityManager()->flush();
        $this->priceRow('recommendation_run', $forYouRun->requireId(), 1_000);
        $this->priceRow('profile_run', $profileRun->requireId(), 200);
        $this->priceRow('story_ai_run', $storyRun->requireId(), 30);
    }

    private function persistStoryRunAt(User $user, \DateTimeImmutable $createdAt): StoryAiRun
    {
        $run = new StoryAiRun($user, StoryAiTask::Title, $createdAt);
        $this->entityManager()->persist($run);
        $this->entityManager()->flush();

        return $run;
    }

    private function persistSummaryRunAt(User $user, \DateTimeImmutable $createdAt): SummaryRun
    {
        $target = OpenedPages::storeTarget($this->entityManager(), $user, $createdAt);
        $run = new SummaryRun($user, $target, $createdAt);
        $this->entityManager()->persist($run);
        $this->entityManager()->flush();

        return $run;
    }

    private function priceRow(string $table, int $id, int $costNanoCredits): void
    {
        $this->entityManager()->getConnection()->executeStatement(
            sprintf('UPDATE %s SET cost_nano_credits = :cost WHERE id = :id', $table),
            ['cost' => $costNanoCredits, 'id' => $id],
        );
    }
}
