<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProfileRun;
use App\Entity\RecommendationRun;
use App\Enum\RunStatus;
use App\Service\Operations\Queue\Model\QueueBacklogModel;
use App\Service\Operations\Queue\Model\QueueName;
use App\Service\Operations\Queue\QueueBacklogSource\QueueBacklogSourceInterface;
use Doctrine\ORM\EntityManagerInterface;

/** What the recommendation and profile run queues still have to do. */
final readonly class RunBacklogRepository implements QueueBacklogSourceInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function queues(): array
    {
        return [QueueName::RecommendationRuns, QueueName::ProfileRuns];
    }

    public function findBacklog(QueueName $queue): QueueBacklogModel
    {
        $runClass = match ($queue) {
            QueueName::RecommendationRuns => RecommendationRun::class,
            QueueName::ProfileRuns => ProfileRun::class,
            default => throw new \LogicException(\sprintf('"%s" is no run queue.', $queue->value)),
        };

        /** @var array{waiting: int|string, oldest: ?string} $row */
        $row = $this->entityManager->createQueryBuilder()
            ->select('COUNT(run.id) AS waiting', 'MIN(run.createdAt) AS oldest')
            ->from($runClass, 'run')
            ->andWhere('run.status IN (:active)')->setParameter('active', RunStatus::active())
            ->getQuery()
            ->getSingleResult();

        return QueueBacklogModel::fromAggregate($row['waiting'], $row['oldest']);
    }
}
