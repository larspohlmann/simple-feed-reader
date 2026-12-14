<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTaskMissReason;
use App\Service\Operations\PlannedTask\Model\PlannedTaskEventModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Every write is one native upsert of its own columns, so recording needs no entity manager state.
 *
 * @extends ServiceEntityRepository<PlannedTaskRun>
 */
final class PlannedTaskRunRepository extends ServiceEntityRepository
{
    private const int FAILURE_MESSAGE_LENGTH = 500;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PlannedTaskRun::class);
    }

    /** @return array<string, PlannedTaskRun> keyed by the task's value */
    public function findAllByTask(): array
    {
        $runs = [];
        foreach ($this->findAll() as $run) {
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

    public function saveMiss(PlannedTaskEventModel $event, PlannedTaskMissReason $reason): void
    {
        $this->upsert($event, [
            'missed_at' => NaiveUtc::format($event->at),
            'miss_reason' => $reason->value,
            'misses_since_kept_up' => 1,
            'finished_at' => NaiveUtc::format($event->at),
        ], 'misses_since_kept_up = misses_since_kept_up + 1');
    }

    public function saveFailure(PlannedTaskEventModel $event, string $message): void
    {
        $this->upsert($event, [
            'failed_at' => NaiveUtc::format($event->at),
            'failure_message' => mb_substr(mb_scrub($message), 0, self::FAILURE_MESSAGE_LENGTH),
            'finished_at' => NaiveUtc::format($event->at),
        ]);
    }

    /** @param array<string, string|int|null> $values */
    private function upsert(PlannedTaskEventModel $event, array $values, ?string $missCounterUpdate = null): void
    {
        $values = ['task' => $event->task->value, 'driver' => $event->driver->value] + $values;
        $connection = $this->getEntityManager()->getConnection();
        $isMySql = DatabasePlatform::isMySql($connection);
        $assignments = [];
        foreach (array_keys($values) as $column) {
            if ($column === 'task') {
                continue;
            }
            $assignments[] = $column === 'misses_since_kept_up' && $missCounterUpdate !== null
                ? $missCounterUpdate
                : \sprintf($isMySql ? '%1$s = VALUES(%1$s)' : '%1$s = excluded.%1$s', $column);
        }
        $connection->executeStatement(
            \sprintf(
                'INSERT INTO planned_task_run (%s) VALUES (%s) %s %s',
                implode(', ', array_keys($values)),
                implode(', ', array_fill(0, \count($values), '?')),
                $isMySql ? 'ON DUPLICATE KEY UPDATE' : 'ON CONFLICT (task) DO UPDATE SET',
                implode(', ', $assignments),
            ),
            array_values($values),
        );
    }
}
