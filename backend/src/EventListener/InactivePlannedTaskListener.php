<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Enum\PlannedTaskDriver;
use App\Service\Operations\PlannedTask\Model\PlannedRunModel;
use App\Service\Operations\PlannedTask\PlannedTaskActivity;
use App\Service\Operations\PlannedTask\PlannedTaskRecorder;
use App\Service\Operations\PlannedTask\ScheduledPlannedTasks;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;

final readonly class InactivePlannedTaskListener
{
    public function __construct(
        private PlannedTaskActivity $activity,
        private ScheduledPlannedTasks $scheduledTasks,
        private PlannedTaskRecorder $recorder,
    ) {
    }

    #[AsEventListener(priority: 10)]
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

        if ($this->activity->isActive($task)) {
            return;
        }

        $event->shouldCancel(true);
        $this->recorder->recordIdle(new PlannedRunModel(PlannedTaskDriver::Scheduler, [$task]));
    }
}
