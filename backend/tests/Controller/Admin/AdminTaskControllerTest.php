<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\EpubExport;
use App\Entity\PlannedTaskRun;
use App\Entity\RecommendationRun;
use App\Entity\User;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Http\Admin\PlannedTasksJson;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\PlannedTask\Model\PlannedRunModel;
use App\Service\Operations\PlannedTask\PlannedTaskRecorder;
use App\Tests\Support\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/** @phpstan-import-type TaskJson from PlannedTasksJson */
final class AdminTaskControllerTest extends ApiTestCase
{
    private const string TASKS = '/api/admin/tasks';
    private const string OVERDUE_COUNT = self::TASKS . '/overdue-count';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = self::createClient();
    }

    public function testWithoutATokenIsRejected(): void
    {
        $this->client->request('GET', self::TASKS);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testAReaderIsForbidden(): void
    {
        $this->getAs($this->factory()->create('reader@example.com'));

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testTheOldQueuesRouteIsGone(): void
    {
        $this->client->request(
            'GET',
            '/api/admin/queues',
            server: $this->bearerFor($this->factory()->create('boss@example.com', roles: ['ROLE_ADMIN'])),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnAdminGetsEveryVisibleTaskWithItsStatusAndBacklogs(): void
    {
        $admin = $this->factory()->create('boss@example.com', roles: ['ROLE_ADMIN']);
        $this->entityManager()->persist(new RecommendationRun($admin, new \DateTimeImmutable('2026-10-28 07:00:00')));
        $this->entityManager()->flush();
        $recorder = self::getContainer()->get(PlannedTaskRecorder::class);
        self::assertInstanceOf(PlannedTaskRecorder::class, $recorder);
        $started = $recorder->recordStarted(new PlannedRunModel(PlannedTaskDriver::Scheduler, [PlannedTask::Refresh]));
        $recorder->recordFinished($started, RunVerdict::Worked);

        $this->getAs($admin);

        self::assertResponseIsSuccessful();
        $tasks = array_column($this->tasks(), null, 'task');
        $refresh = $tasks['refresh'];
        self::assertSame('scheduler', $refresh['driver']);
        self::assertSame('on_time', $refresh['status']);
        self::assertSame(0, $refresh['missesSinceKeptUp']);
        self::assertNotNull($refresh['startedAt']);
        self::assertNotNull($refresh['finishedAt']);
        self::assertFalse($refresh['unfinished']);
        self::assertNotNull($refresh['keptUpAt']);
        self::assertNull($refresh['missedAt']);
        self::assertNull($refresh['missReason']);
        self::assertNull($refresh['failedAt']);
        self::assertNull($refresh['failureMessage']);
        self::assertSame(['due_feeds'], array_column($refresh['backlogs'], 'queue'));
        $advance = $tasks['recommendation_runs_advance'];
        self::assertNull($advance['driver']);
        self::assertNull($advance['startedAt']);
        self::assertSame('on_time', $advance['status']);
        $runs = array_column($advance['backlogs'], null, 'queue')['recommendation_runs'];
        self::assertSame(1, $runs['waiting']);
        self::assertSame('2026-10-28T07:00:00+00:00', $runs['oldestQueuedAt']);
    }

    public function testTheEpubExportsRowIsHiddenWhileNobodyHasAnExport(): void
    {
        $this->getAs($this->factory()->create('boss@example.com', roles: ['ROLE_ADMIN']));

        self::assertNotContains('epub_exports', array_column($this->tasks(), 'task'));
    }

    public function testAWaitingEpubExportShowsItsRowWithItsAge(): void
    {
        $admin = $this->factory()->create('boss@example.com', roles: ['ROLE_ADMIN']);
        $createdAt = new \DateTimeImmutable('2026-10-28 07:00:00');
        $this->entityManager()->persist(new EpubExport($admin, 'Saved', 'saved.epub', 1, $createdAt));
        $this->entityManager()->flush();

        $this->getAs($admin);

        $backlogs = array_column($this->tasks(), null, 'task')['epub_exports']['backlogs'];
        self::assertSame(['epub_exports'], array_column($backlogs, 'queue'));
        self::assertSame(1, $backlogs[0]['waiting']);
        self::assertSame('2026-10-28T07:00:00+00:00', $backlogs[0]['oldestQueuedAt']);
    }

    public function testTheOverdueCountWithoutATokenIsRejected(): void
    {
        $this->client->request('GET', self::OVERDUE_COUNT);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testAReaderMayNotReadTheOverdueCount(): void
    {
        $this->getAs($this->factory()->create('reader@example.com'), self::OVERDUE_COUNT);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testNothingRecordedCountsNoOverdueTask(): void
    {
        $this->getAs($this->factory()->create('boss@example.com', roles: ['ROLE_ADMIN']), self::OVERDUE_COUNT);

        self::assertResponseIsSuccessful();
        self::assertSame(['overdue' => 0], $this->payload($this->client));
    }

    public function testATaskWithoutAGoodRunForTwoHoursIsCounted(): void
    {
        $admin = $this->factory()->create('boss@example.com', roles: ['ROLE_ADMIN']);
        $this->storeKeptUpRun(PlannedTask::Refresh, PlannedTaskDriver::Scheduler, '-2 hours');

        $this->getAs($admin, self::OVERDUE_COUNT);

        self::assertResponseIsSuccessful();
        self::assertSame(['overdue' => 1], $this->payload($this->client));
    }

    public function testTheListMarksTheOverdueTaskAndNotTheHealthyOne(): void
    {
        $admin = $this->factory()->create('boss@example.com', roles: ['ROLE_ADMIN']);
        $this->storeKeptUpRun(PlannedTask::Refresh, PlannedTaskDriver::Scheduler, '-2 hours');
        $this->storeKeptUpRun(PlannedTask::ImageVerification, PlannedTaskDriver::Scheduler, '-10 seconds');

        $this->getAs($admin);

        $tasks = array_column($this->tasks(), null, 'task');
        self::assertTrue($tasks['refresh']['overdue']);
        self::assertFalse($tasks['image_verification']['overdue']);
        self::assertNull($this->payload($this->client)['stopped']);
    }

    public function testTheListNamesTheDriverThatStopped(): void
    {
        $admin = $this->factory()->create('boss@example.com', roles: ['ROLE_ADMIN']);
        $since = $this->storeKeptUpRun(PlannedTask::Refresh, PlannedTaskDriver::Tick, '-2 hours');

        $this->getAs($admin);

        self::assertSame(
            ['driver' => 'tick', 'since' => $since->format(\DATE_ATOM)],
            $this->payload($this->client)['stopped'],
        );
    }

    private function storeKeptUpRun(PlannedTask $task, PlannedTaskDriver $driver, string $ago): \DateTimeImmutable
    {
        $at = new \DateTimeImmutable($ago, new \DateTimeZone('UTC'));
        $run = new PlannedTaskRun($task, $driver);
        foreach (['startedAt', 'finishedAt', 'keptUpAt'] as $field) {
            (new \ReflectionProperty(PlannedTaskRun::class, $field))->setValue($run, $at);
        }
        $this->entityManager()->persist($run);
        $this->entityManager()->flush();

        return $at;
    }

    private function getAs(User $user, string $path = self::TASKS): void
    {
        $this->client->request(
            'GET',
            $path,
            server: $this->bearerFor($user),
        );
    }

    /** @return list<TaskJson> */
    private function tasks(): array
    {
        /** @var list<TaskJson> $tasks */
        $tasks = $this->payload($this->client)['tasks'];

        return $tasks;
    }
}
