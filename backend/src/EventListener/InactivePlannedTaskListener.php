<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\Operations\PlannedTask\PlannedTaskActivity;
use App\Service\Operations\PlannedTask\ScheduledPlannedTasks;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;

final readonly class InactivePlannedTaskListener
{
    public function __construct(
        private PlannedTaskActivity $activity,
        private ScheduledPlannedTasks $scheduledTasks,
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

        if (!$this->activity->isActive($task)) {
            $event->shouldCancel(true);
        }
    }
}
