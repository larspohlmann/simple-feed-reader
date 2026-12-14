<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PlannedTaskRun>
 */
final class PlannedTaskRunRepository extends ServiceEntityRepository
{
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

    public function findByTask(PlannedTask $task): ?PlannedTaskRun
    {
        return $this->find($task);
    }

    public function saveRun(PlannedTaskRun $run): void
    {
        $entityManager = $this->getEntityManager();
        $entityManager->persist($run);
        $entityManager->flush();
    }
}
