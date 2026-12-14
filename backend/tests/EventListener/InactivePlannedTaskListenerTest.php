<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Entity\User;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Enum\UserStatus;
use App\Repository\PlannedTaskRunRepository;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\PlannedTask\Model\PlannedTaskEventModel;
use App\Service\Operations\PlannedTask\Model\PlannedTaskStatus;
use App\Service\Operations\PlannedTask\PlannedTaskOverview;
use App\Service\Operations\Worker\RebuildDueTrendingStories;
use App\Service\Operations\Worker\RefreshDueFeeds;
use App\Service\Operations\Worker\WorkerSchedule;
use App\Tests\DbTestCase;
use App\Tests\Support\NewUserStatus;
use Doctrine\DBAL\Connection;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackTrigger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class InactivePlannedTaskListenerTest extends DbTestCase
{
    public function testAnInactiveTaskIsCancelled(): void
    {
        $event = $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-1');

        self::assertTrue($event->shouldCancel());
    }

    public function testAnActiveTaskRuns(): void
    {
        $this->persistRecentlyLoggedInReader();

        $event = $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-2');

        self::assertFalse($event->shouldCancel());
    }

    public function testAMessageWithoutATaskIsLeftAlone(): void
    {
        $event = $this->dispatchPreRun(new ServiceCallMessage(WorkerSchedule::class), 'firing-3');

        self::assertFalse($event->shouldCancel());
    }

    public function testACancelledFiringRecordsAFinishedNothingDueRun(): void
    {
        $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-4');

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

    public function testACancelledFiringLeavesTheNextTasksRunRecorded(): void
    {
        $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-5');
        $message = new ServiceCallMessage(RefreshDueFeeds::class);
        $context = $this->context('firing-6');

        $this->dispatcher()->dispatch(new PreRunEvent($this->schedule(), $context, $message));
        $this->dispatcher()->dispatch(new PostRunEvent($this->schedule(), $context, $message, RunVerdict::Worked));

        self::assertEquals(2, $this->connection()->fetchOne('SELECT COUNT(*) FROM planned_task_run'));
        self::assertNotNull($this->connection()->fetchOne(
            'SELECT kept_up_at FROM planned_task_run WHERE task = ?',
            [PlannedTask::Refresh->value],
        ));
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
        $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-7');

        $this->persistRecentlyLoggedInReader();

        self::assertSame(PlannedTaskStatus::OnTime, $this->listedStatusOf(PlannedTask::Trending));
    }

    private function persistRecentlyLoggedInReader(): void
    {
        $user = new User('reader@example.com', new \DateTimeImmutable('2026-07-01 10:00:00'));
        NewUserStatus::apply($user, UserStatus::Active, new \DateTimeImmutable('2026-07-01 10:00:00'));
        $user->setLastLoginAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }

    private function dispatchPreRun(ServiceCallMessage $message, string $firingId): PreRunEvent
    {
        $event = new PreRunEvent($this->schedule(), $this->context($firingId), $message);
        $this->dispatcher()->dispatch($event);

        return $event;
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

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
