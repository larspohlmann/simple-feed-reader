<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Entity\User;
use App\Enum\PlannedTask;
use App\Enum\UserStatus;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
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

    public function testACancelledFiringRecordsNoRun(): void
    {
        $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-4');

        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM planned_task_run'));
    }

    public function testACancelledFiringLeavesTheNextTasksRunRecorded(): void
    {
        $this->dispatchPreRun(new ServiceCallMessage(RebuildDueTrendingStories::class), 'firing-5');
        $message = new ServiceCallMessage(RefreshDueFeeds::class);
        $context = $this->context('firing-6');

        $this->dispatcher()->dispatch(new PreRunEvent($this->schedule(), $context, $message));
        $this->dispatcher()->dispatch(new PostRunEvent($this->schedule(), $context, $message, RunVerdict::Worked));

        self::assertEquals(1, $this->connection()->fetchOne('SELECT COUNT(*) FROM planned_task_run'));
        self::assertNotNull($this->connection()->fetchOne(
            'SELECT kept_up_at FROM planned_task_run WHERE task = ?',
            [PlannedTask::Refresh->value],
        ));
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

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
