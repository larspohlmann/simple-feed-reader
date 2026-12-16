<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Enum\PlannedTaskDriver;
use App\Service\Curation\Recommendation\Run\Model\RecommendationDriverKind;
use App\Service\Curation\Recommendation\Run\WorkerPresence;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Operations\PlannedTask\Model\PlannedRunModel;
use App\Service\Operations\PlannedTask\Model\StartedRunModel;
use App\Service\Operations\PlannedTask\PlannedTaskActivity;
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
        private readonly PlannedTaskActivity $activity,
        private readonly WorkerPresence $presence,
    ) {
    }

    #[AsEventListener]
    public function onPreRun(PreRunEvent $event): void
    {
        $message = $event->getMessage();
        if (!$message instanceof ServiceCallMessage) {
            return;
        }
        $task = $this->scheduledTasks->findTask($message->getServiceId());
        if (null === $task) {
            return;
        }

        $run = new PlannedRunModel(PlannedTaskDriver::Scheduler, [$task]);
        if (!$this->activity->isActive($task)) {
            $event->shouldCancel(true);
            $this->recorder->recordIdle($run);
            $this->presence->mark(RecommendationDriverKind::PersistentWorker);

            return;
        }

        $this->startedRuns[$event->getMessageContext()->id] = $this->recorder->recordStarted($run);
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
