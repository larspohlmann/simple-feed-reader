<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TrendingEntryAnalysis;
use App\Service\Curation\Trending\Model\StoredEntryAnalysisModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The store of headline analyses every reader's build shares; the window read joins it (#2906).
 *
 * @extends ServiceEntityRepository<TrendingEntryAnalysis>
 */
final class TrendingEntryAnalysisRepository extends ServiceEntityRepository
{
    private const int BATCH_ROWS = 120;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrendingEntryAnalysis::class);
    }

    /**
     * Two builds may save the same entry, so each row is upserted. An entry deleted since the window read is skipped.
     *
     * @param array<int, StoredEntryAnalysisModel> $analysesByEntry
     */
    public function saveAll(array $analysesByEntry): void
    {
        foreach (array_chunk($analysesByEntry, self::BATCH_ROWS, true) as $batch) {
            try {
                $this->upsert($batch);
            } catch (ForeignKeyConstraintViolationException) {
                $this->upsert(array_intersect_key($batch, array_flip($this->findExistingEntryIds(array_keys($batch)))));
            }
        }
    }

    /** @param array<int, StoredEntryAnalysisModel> $analysesByEntry */
    private function upsert(array $analysesByEntry): void
    {
        if ($analysesByEntry === []) {
            return;
        }
        $connection = $this->getEntityManager()->getConnection();
        $parameters = [];
        foreach ($analysesByEntry as $entryId => $analysis) {
            array_push(
                $parameters,
                $entryId,
                $analysis->inputHash,
                $analysis->payload,
                $analysis->analysedAt->format('Y-m-d H:i:s'),
            );
        }
        $connection->executeStatement(
            'INSERT INTO trending_entry_analysis (entry_id, input_hash, payload, analysed_at) VALUES '
            . implode(', ', array_fill(0, \count($analysesByEntry), '(?, ?, ?, ?)')) . ' '
            . self::buildUpsertOnChangedInputClause($connection),
            $parameters,
        );
    }

    /**
     * A row whose analysis is unchanged keeps its analysed_at: a second reader's save of the same entry must not make
     * it arrive again for the first reader's next tick. MySQL assigns left to right, so each test reads the stored row
     * before its column is overwritten.
     */
    private static function buildUpsertOnChangedInputClause(Connection $connection): string
    {
        if (DatabasePlatform::isMySql($connection)) {
            $changed = 'input_hash <> VALUES(input_hash)'
                . ' OR CAST(payload AS BINARY) <> CAST(VALUES(payload) AS BINARY)';

            return 'ON DUPLICATE KEY UPDATE'
                . \sprintf(' analysed_at = IF(%s, VALUES(analysed_at), analysed_at),', $changed)
                . \sprintf(' payload = IF(%s, VALUES(payload), payload),', $changed)
                . ' input_hash = VALUES(input_hash)';
        }

        return 'ON CONFLICT (entry_id) DO UPDATE SET'
            . ' input_hash = excluded.input_hash, payload = excluded.payload, analysed_at = excluded.analysed_at'
            . ' WHERE trending_entry_analysis.input_hash <> excluded.input_hash'
            . ' OR trending_entry_analysis.payload <> excluded.payload';
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<int>
     */
    private function findExistingEntryIds(array $entryIds): array
    {
        /** @var list<int|string> $existingIds */
        $existingIds = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM entry WHERE id IN (?)',
            [$entryIds],
            [ArrayParameterType::INTEGER],
        );

        return array_map(static fn (int|string $entryId): int => (int) $entryId, $existingIds);
    }
}
