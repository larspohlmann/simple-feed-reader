<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Enum\PlannedTaskDriver;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Operations\PlannedTask\Model\PlannedRunModel;
use App\Service\Operations\PlannedTask\Model\StartedRunModel;
use App\Service\Operations\PlannedTask\PlannedTaskRecorder;
use App\Service\Operations\PlannedTask\ScheduledPlannedTasks;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Contracts\Service\ResetInterface;

final class PlannedTaskRunListener implements ResetInterface
{
    /** @var array<string, StartedRunModel> */
    private array $startedRuns = [];

    public function __construct(
        private readonly PlannedTaskRecorder $recorder,
        private readonly ScheduledPlannedTasks $scheduledTasks,
    ) {
    }

    #[AsEventListener]
    public function onPreRun(PreRunEvent $event): void
    {
        if ($event->shouldCancel()) {
            return;
        }

        $message = $event->getMessage();
        if (!$message instanceof ServiceCallMessage) {
            return;
        }
        $task = $this->scheduledTasks->findTask($message->getServiceId());
        if (null === $task) {
            return;
        }

        $this->startedRuns[$event->getMessageContext()->id] = $this->recorder->recordStarted(
            new PlannedRunModel(PlannedTaskDriver::Scheduler, [$task]),
        );
    }

    #[AsEventListener]
    public function onPostRun(PostRunEvent $event): void
    {
        $started = $this->takeStartedRun($event->getMessageContext()->id);
        $message = $event->getMessage();
        if (null === $started || !$message instanceof ServiceCallMessage) {
            return;
        }
        $result = $event->getResult();
        if (!$result instanceof VerdictReportInterface) {
            throw new \LogicException(
                sprintf('Scheduled service %s returned no verdict report.', $message->getServiceId()),
            );
        }

        $this->recorder->recordFinished($started, $result);
    }

    #[AsEventListener]
    public function onFailure(FailureEvent $event): void
    {
        $started = $this->takeStartedRun($event->getMessageContext()->id);
        if (null === $started) {
            return;
        }

        $this->recorder->recordFailure($started, $event->getError());
    }

    public function reset(): void
    {
        $this->startedRuns = [];
    }

    private function takeStartedRun(string $messageId): ?StartedRunModel
    {
        $started = $this->startedRuns[$messageId] ?? null;
        unset($this->startedRuns[$messageId]);

        return $started;
    }
}
