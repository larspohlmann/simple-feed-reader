<?php

declare(strict_types=1);

namespace App\Http\Admin;

use App\Service\Operations\PlannedTask\Model\PlannedTaskStatusModel;
use App\Service\Operations\Queue\Model\QueueDepthModel;

/**
 * @phpstan-type TaskJson array{
 *     task: string,
 *     status: string,
 *     expectedSeconds: int,
 *     driver: ?string,
 *     startedAt: ?string,
 *     finishedAt: ?string,
 *     unfinished: bool,
 *     keptUpAt: ?string,
 *     keptUpMillis: ?int,
 *     missedAt: ?string,
 *     missReason: ?string,
 *     missesSinceKeptUp: int,
 *     failedAt: ?string,
 *     failureMessage: ?string,
 *     backlogs: list<array{queue: string, waiting: int, oldestQueuedAt: ?string}>
 * }
 */
final readonly class PlannedTasksJson
{
    /**
     * @param list<PlannedTaskStatusModel> $statuses
     *
     * @return array{tasks: list<TaskJson>}
     */
    public static function from(array $statuses): array
    {
        return ['tasks' => array_map(self::task(...), $statuses)];
    }

    /** @return TaskJson */
    private static function task(PlannedTaskStatusModel $status): array
    {
        $run = $status->run;

        return [
            'task' => $status->task->value,
            'status' => $status->status->value,
            'expectedSeconds' => $status->expectedSeconds,
            'driver' => $run?->getDriver()->value,
            'startedAt' => $run?->getStartedAt()?->format(\DATE_ATOM),
            'finishedAt' => $run?->getFinishedAt()?->format(\DATE_ATOM),
            'unfinished' => $run?->isUnfinished() ?? false,
            'keptUpAt' => $run?->getKeptUpAt()?->format(\DATE_ATOM),
            'keptUpMillis' => $run?->getKeptUpMillis(),
            'missedAt' => $run?->getMissedAt()?->format(\DATE_ATOM),
            'missReason' => $run?->getMissReason()?->value,
            'missesSinceKeptUp' => $run?->getMissesSinceKeptUp() ?? 0,
            'failedAt' => $run?->getFailedAt()?->format(\DATE_ATOM),
            'failureMessage' => $run?->getFailureMessage(),
            'backlogs' => array_map(self::backlog(...), $status->backlogs),
        ];
    }

    /** @return array{queue: string, waiting: int, oldestQueuedAt: ?string} */
    private static function backlog(QueueDepthModel $depth): array
    {
        return [
            'queue' => $depth->queue->value,
            'waiting' => $depth->backlog->waiting,
            'oldestQueuedAt' => $depth->backlog->oldestQueuedAt?->format(\DATE_ATOM),
        ];
    }
}
