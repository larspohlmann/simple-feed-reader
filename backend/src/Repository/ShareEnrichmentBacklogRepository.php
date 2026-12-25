<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ShareEnrichment;
use App\Enum\ShareEnrichmentKind;
use App\Service\Operations\Queue\Model\QueueBacklogModel;
use App\Service\Operations\Queue\Model\QueueName;
use App\Service\Operations\Queue\QueueBacklogSource\QueueBacklogSourceInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * What the share-enrichment queues still have to do, one backlog per kind.
 *
 * @extends ServiceEntityRepository<ShareEnrichment>
 */
final class ShareEnrichmentBacklogRepository extends ServiceEntityRepository implements QueueBacklogSourceInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ShareEnrichment::class);
    }

    public function queues(): array
    {
        return [
            QueueName::ShareEnrichmentAppView,
            QueueName::ShareEnrichmentLinkCards,
            QueueName::ShareEnrichmentSelfThread,
        ];
    }

    public function findBacklog(QueueName $queue): QueueBacklogModel
    {
        $kind = match ($queue) {
            QueueName::ShareEnrichmentAppView => ShareEnrichmentKind::AppView,
            QueueName::ShareEnrichmentLinkCards => ShareEnrichmentKind::LinkCards,
            QueueName::ShareEnrichmentSelfThread => ShareEnrichmentKind::SelfThread,
            default => throw new \LogicException(\sprintf('"%s" is no share-enrichment queue.', $queue->value)),
        };
        /** @var array{waiting: int|string, oldest: ?string} $row */
        $row = $this->createQueryBuilder('s')
            ->select('COUNT(s.id) AS waiting', 'MIN(s.queuedAt) AS oldest')
            ->andWhere('s.kind = :kind')->setParameter('kind', $kind)
            ->andWhere('s.doneAt IS NULL')
            ->getQuery()
            ->getSingleResult();

        return QueueBacklogModel::fromAggregate($row['waiting'], $row['oldest']);
    }
}
