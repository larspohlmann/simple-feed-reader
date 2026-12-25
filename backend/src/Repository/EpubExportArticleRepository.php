<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<EpubExportArticle> */
final class EpubExportArticleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EpubExportArticle::class);
    }

    /**
     * @param list<int> $exportIds
     *
     * @return array<int, int> prepared articles by export id
     */
    public function countPreparedByExport(array $exportIds): array
    {
        if ($exportIds === []) {
            return [];
        }

        /** @var list<array{exportId: int|string, prepared: int|string}> $rows */
        $rows = $this->createQueryBuilder('article')
            ->select('IDENTITY(article.export) AS exportId', 'COUNT(article.id) AS prepared')
            ->where('article.export IN (:exportIds)')
            ->andWhere('article.isPrepared = true')
            ->setParameter('exportIds', $exportIds)
            ->groupBy('article.export')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['exportId']] = (int) $row['prepared'];
        }

        return $counts;
    }

    public function findNextUnprepared(EpubExport $export): ?EpubExportArticle
    {
        return $this->findOneBy(['export' => $export, 'isPrepared' => false], ['position' => 'ASC']);
    }

    /** @return list<EpubExportArticle> by position */
    public function findAllForExport(EpubExport $export): array
    {
        return $this->findBy(['export' => $export], ['position' => 'ASC']);
    }

    public function deleteAllForExport(EpubExport $export): void
    {
        $this->createQueryBuilder('article')
            ->delete()
            ->where('article.export = :export')
            ->setParameter('export', $export)
            ->getQuery()
            ->execute();
    }
}
