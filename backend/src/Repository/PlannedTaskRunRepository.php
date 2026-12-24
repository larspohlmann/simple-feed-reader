<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskMissReason;
use App\Service\Operations\PlannedTask\Model\PlannedTaskEventModel;
use App\Service\Operations\PlannedTask\PlannedTaskRuns\PlannedTaskRunsInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Writes are native upserts, never through the unit of work.
 *
 * @extends ServiceEntityRepository<PlannedTaskRun>
 */
final class PlannedTaskRunRepository extends ServiceEntityRepository implements PlannedTaskRunsInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PlannedTaskRun::class);
    }

    /** @return array<string, PlannedTaskRun> keyed by the task's value, without a task this release does not know */
    public function findAllByTask(): array
    {
        $runs = [];
        foreach ($this->findBy(['task' => PlannedTask::cases()]) as $run) {
            $runs[$run->getTask()->value] = $run;
        }

        return $runs;
    }

    public function saveStarted(PlannedTaskEventModel $event): void
    {
        $this->upsert($event, ['started_at' => NaiveUtc::format($event->at), 'finished_at' => null]);
    }

    public function saveKeptUp(PlannedTaskEventModel $event, int $millis): void
    {
        $this->upsert($event, [
            'kept_up_at' => NaiveUtc::format($event->at),
            'kept_up_millis' => $millis,
            'misses_since_kept_up' => 0,
            'finished_at' => NaiveUtc::format($event->at),
        ]);
    }

    public function saveIdle(PlannedTaskEventModel $event): void
    {
        $this->upsert($event, [
            'started_at' => NaiveUtc::format($event->at),
            'kept_up_at' => NaiveUtc::format($event->at),
            'kept_up_millis' => 0,
            'misses_since_kept_up' => 0,
            'finished_at' => NaiveUtc::format($event->at),
        ]);
    }

    public function saveMiss(PlannedTaskEventModel $event, PlannedTaskMissReason $reason): void
    {
        $this->upsert(
            $event,
            [
                'missed_at' => NaiveUtc::format($event->at),
                'miss_reason' => $reason->value,
                'finished_at' => NaiveUtc::format($event->at),
            ],
            ', misses_since_kept_up = misses_since_kept_up + 1',
            ['misses_since_kept_up' => 1],
        );
    }

    public function saveFailure(PlannedTaskEventModel $event, ?string $message): void
    {
        $this->upsert($event, [
            'failed_at' => NaiveUtc::format($event->at),
            'failure_message' => $message,
            'finished_at' => NaiveUtc::format($event->at),
        ]);
    }

    /**
     * @param array<string, string|int|null> $updated   columns the incoming row overwrites
     * @param array<string, int>             $insertOnly columns only a new row takes
     */
    private function upsert(
        PlannedTaskEventModel $event,
        array $updated,
        string $extraAssignment = '',
        array $insertOnly = [],
    ): void {
        $updated = ['driver' => $event->driver->value] + $updated;
        $values = ['task' => $event->task->value] + $updated + $insertOnly;
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            \sprintf(
                'INSERT INTO planned_task_run (%s) VALUES (%s) %s%s',
                implode(', ', array_keys($values)),
                implode(', ', array_fill(0, \count($values), '?')),
                DatabasePlatform::buildUpsertClause($connection, ['task'], array_keys($updated)),
                $extraAssignment,
            ),
            array_values($values),
        );
    }
}
