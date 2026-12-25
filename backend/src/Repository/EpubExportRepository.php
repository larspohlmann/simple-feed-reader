<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EpubExport;
use App\Enum\EpubExportStatus;
use App\Repository\Exception\RecordNotFoundException;
use App\Service\Operations\Queue\Model\QueueBacklogModel;
use App\Service\Operations\Queue\Model\QueueName;
use App\Service\Operations\Queue\QueueBacklogSource\QueueBacklogSourceInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<EpubExport> */
final class EpubExportRepository extends ServiceEntityRepository implements QueueBacklogSourceInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EpubExport::class);
    }

    /** @return list<EpubExport> newest first */
    public function findAllForUser(int $userId): array
    {
        /** @var list<EpubExport> $exports */
        $exports = $this->createQueryBuilder('export')
            ->where('IDENTITY(export.user) = :user')
            ->setParameter('user', $userId)
            ->orderBy('export.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $exports;
    }

    /** @throws RecordNotFoundException */
    public function requireOneForUser(int $userId, int $exportId): EpubExport
    {
        $export = $this->findOneBy(['id' => $exportId, 'user' => $userId]);

        return $export ?? throw new RecordNotFoundException('No such export.');
    }

    public function countUnfinishedForUser(int $userId): int
    {
        return (int) $this->buildUnfinishedQuery()
            ->select('COUNT(export.id)')
            ->andWhere('IDENTITY(export.user) = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return list<EpubExport> the oldest finished ones, as many as the exports exceed $keep, oldest first */
    public function findSurplusForUser(int $userId, int $keep): array
    {
        $exports = $this->findAllForUser($userId);
        $finished = array_values(array_filter(
            array_reverse($exports),
            static fn (EpubExport $export): bool => !$export->isUnfinished(),
        ));

        return \array_slice($finished, 0, max(0, \count($exports) - $keep));
    }

    public function findNextUnfinished(): ?EpubExport
    {
        $export = $this->buildUnfinishedQuery()
            ->orderBy('export.id')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $export instanceof EpubExport ? $export : null;
    }

    public function hasUnfinished(): bool
    {
        return ExistenceQuery::hasAnyRow($this->buildUnfinishedQuery()->select('export.id'));
    }

    public function hasAny(): bool
    {
        return ExistenceQuery::hasAnyRow($this->createQueryBuilder('export')->select('export.id'));
    }

    public function queues(): array
    {
        return [QueueName::EpubExports];
    }

    public function findBacklog(QueueName $queue): QueueBacklogModel
    {
        /** @var array{waiting: int|string, oldest: ?string} $row */
        $row = $this->buildUnfinishedQuery()
            ->select('COUNT(export.id) AS waiting', 'MIN(export.createdAt) AS oldest')
            ->getQuery()
            ->getSingleResult();

        return QueueBacklogModel::fromAggregate($row['waiting'], $row['oldest']);
    }

    private function buildUnfinishedQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('export')
            ->andWhere('export.status IN (:unfinished)')
            ->setParameter('unfinished', [EpubExportStatus::Queued, EpubExportStatus::Preparing]);
    }
}
