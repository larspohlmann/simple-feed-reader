<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Worker\RefreshDueFeeds;
use App\Service\Operations\Worker\WorkerSchedule;
use App\Tests\DbTestCase;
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

        $this->dispatcher()->dispatch(new PreRunEvent($this->schedule(), $context, $message));
        $this->dispatcher()->dispatch(new PostRunEvent($this->schedule(), $context, $message, RunVerdict::Worked));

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
