<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Repository\PlannedTaskRunRepository;
use App\Service\Curation\Recommendation\Run\WorkerPresence;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\PlannedTask\Model\PlannedTaskEventModel;
use App\Service\Operations\PlannedTask\Model\PlannedTaskStatus;
use App\Service\Operations\PlannedTask\PlannedTaskOverview;
use App\Service\Operations\Worker\AdvanceRecommendationRuns;
use App\Service\Operations\Worker\RebuildDueTrendingStories;
use App\Service\Operations\Worker\RefreshDueFeeds;
use App\Service\Operations\Worker\WorkerSchedule;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;
use Doctrine\DBAL\Connection;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackTrigger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class PlannedTaskRunListenerTest extends DbTestCase
{
    use SeedsUsers;

    public function testAFinishedRunRecordsItsVerdict(): void
    {
        $message = new ServiceCallMessage(RefreshDueFeeds::class);
        $context = $this->context('firing-1');

        $this->dispatcher()->dispatch(new PreRunEvent($this->schedule(), $context, $message));
        self::assertNull($this->column('kept_up_at'));
        $this->dispatcher()->dispatch(new PostRunEvent($this->schedule(), $context, $message, RunVerdict::Worked));

        self::assertNotNull($this->column('kept_up_at'));
        self::assertSame(PlannedTaskDriver::Scheduler->value, $this->column('driver'));
    }

    public function testAFailedRunRecordsTheError(): void
    {
        $message = new ServiceCallMessage(RefreshDueFeeds::class);
        $context = $this->context('firing-2');

        $this->dispatcher()->dispatch(new PreRunEvent($this->schedule(), $context, $message));
        $this->dispatcher()->dispatch(
            new FailureEvent($this->schedule(), $context, $message, new \RuntimeException('feed fetch broke')),
        );

        self::assertSame('feed fetch broke', $this->column('failure_message'));
    }

    public function testAnUnmappedMessageIsIgnored(): void
    {
        $message = new ServiceCallMessage(WorkerSchedule::class);
        $context = $this->context('firing-3');
        $event = new PreRunEvent($this->schedule(), $context, $message);

        $this->dispatcher()->dispatch($event);
        $this->dispatcher()->dispatch(new PostRunEvent($this->schedule(), $context, $message, RunVerdict::Worked));

        self::assertFalse($event->shouldCancel());
        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM planned_task_run'));
    }

    public function testAMessageThatCallsNoServiceIsIgnored(): void
    {
        $event = new PreRunEvent($this->schedule(), $this->context('firing-6'), new \stdClass());

        $this->dispatcher()->dispatch($event);

        self::assertFalse($event->shouldCancel());
        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM planned_task_run'));
    }

    public function testAFinishWithoutARecordedStartIsSkipped(): void
    {
        $message = new ServiceCallMessage(RefreshDueFeeds::class);

        $this->dispatcher()->dispatch(
            new PostRunEvent($this->schedule(), $this->context('firing-4'), $message, RunVerdict::Worked),
        );

        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM planned_task_run'));
    }

    public function testAResultWithoutAVerdictReportIsAProgrammingError(): void
    {
        $message = new ServiceCallMessage(RefreshDueFeeds::class);
        $context = $this->context('firing-5');
        $this->dispatcher()->dispatch(new PreRunEvent($this->schedule(), $context, $message));

        $this->expectException(\LogicException::class);

        $this->dispatcher()->dispatch(new PostRunEvent($this->schedule(), $context, $message, null));
    }

    public function testAnInactiveTaskIsCancelled(): void
    {
        $event = $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-7');

        self::assertTrue($event->shouldCancel());
    }

    public function testAnActiveTaskRuns(): void
    {
        $this->user('reader@example.com', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        $event = $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-8');

        self::assertFalse($event->shouldCancel());
    }

    public function testACancelledFiringRecordsAFinishedNothingDueRun(): void
    {
        $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-9');

        $run = $this->connection()->fetchAllAssociative('SELECT * FROM planned_task_run');
        self::assertCount(1, $run);
        self::assertSame(PlannedTask::Trending->value, $run[0]['task']);
        self::assertSame(PlannedTaskDriver::Scheduler->value, $run[0]['driver']);
        self::assertNotNull($run[0]['kept_up_at']);
        self::assertSame($run[0]['kept_up_at'], $run[0]['started_at']);
        self::assertSame($run[0]['kept_up_at'], $run[0]['finished_at']);
        self::assertNull($run[0]['missed_at']);
        self::assertEquals(0, $run[0]['misses_since_kept_up']);
    }

    public function testACancelledFiringStillShowsTheWorkerAsRunning(): void
    {
        $presence = self::getContainer()->get(WorkerPresence::class);
        self::assertInstanceOf(WorkerPresence::class, $presence);
        self::assertFalse($presence->hasPersistentRecommendationWorker());

        $event = $this->dispatchPreRun(new ServiceCallMessage(AdvanceRecommendationRuns::class), 'firing-13');

        self::assertTrue($event->shouldCancel());
        self::assertTrue($presence->hasPersistentRecommendationWorker());
    }

    public function testACancelledFiringLeavesTheNextTasksRunRecorded(): void
    {
        $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-10');
        $message = new ServiceCallMessage(RefreshDueFeeds::class);
        $context = $this->context('firing-11');

        $this->dispatcher()->dispatch(new PreRunEvent($this->schedule(), $context, $message));
        $this->dispatcher()->dispatch(new PostRunEvent($this->schedule(), $context, $message, RunVerdict::Worked));

        self::assertEquals(2, $this->connection()->fetchOne('SELECT COUNT(*) FROM planned_task_run'));
        self::assertNotNull($this->column('kept_up_at'));
    }

    public function testATaskComingBackIntoUseAfterACancelledFiringIsOnTime(): void
    {
        $this->runs()->saveKeptUp(
            new PlannedTaskEventModel(
                PlannedTask::Trending,
                PlannedTaskDriver::Scheduler,
                new \DateTimeImmutable('-3 hours', new \DateTimeZone('UTC')),
            ),
            1000,
        );
        $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-12');

        $this->user('reader@example.com', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        self::assertSame(PlannedTaskStatus::OnTime, $this->listedStatusOf(PlannedTask::Trending));
    }

    private function dispatchPreRun(ServiceCallMessage $message, string $firingId): PreRunEvent
    {
        $event = new PreRunEvent($this->schedule(), $this->context($firingId), $message);
        $this->dispatcher()->dispatch($event);

        return $event;
    }

    private function listedStatusOf(PlannedTask $task): PlannedTaskStatus
    {
        $overview = self::getContainer()->get(PlannedTaskOverview::class);
        self::assertInstanceOf(PlannedTaskOverview::class, $overview);
        foreach ($overview->list() as $model) {
            if ($model->task === $task) {
                return $model->status;
            }
        }

        self::fail($task->value . ' is not listed');
    }

    private function runs(): PlannedTaskRunRepository
    {
        $runs = self::getContainer()->get(PlannedTaskRunRepository::class);
        self::assertInstanceOf(PlannedTaskRunRepository::class, $runs);

        return $runs;
    }

    private function column(string $name): mixed
    {
        return $this->connection()->fetchOne(
            sprintf('SELECT %s FROM planned_task_run WHERE task = ?', $name),
            [PlannedTask::Refresh->value],
        ) ?: null;
    }

    private function context(string $id): MessageContext
    {
        return new MessageContext(
            'worker',
            $id,
            new CallbackTrigger(static fn (): ?\DateTimeImmutable => null),
            new \DateTimeImmutable(),
        );
    }

    private function schedule(): ScheduleProviderInterface
    {
        $schedule = self::getContainer()->get(WorkerSchedule::class);
        self::assertInstanceOf(ScheduleProviderInterface::class, $schedule);

        return $schedule;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
