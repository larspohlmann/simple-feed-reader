<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CanonicalItem;
use App\Entity\Entry;
use App\Entity\EntryLabelRemoval;
use App\Entity\Subscription;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * The copies every list folds (DuplicateCollapseDql), cross-posts included. Your Stream also folds posts under the
 * article they link to; those are no copies of it.
 */
final readonly class EntryCopyRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param list<int> $entryIds
     *
     * @return array<int, list<int>> by entry id, itself and its copies in the user's feeds, lowest id first
     */
    public function findCopyIds(int $userId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        $copyIds = [];
        foreach ($entryIds as $entryId) {
            $copyIds[$entryId] = [$entryId => $entryId];
        }
        foreach ($this->buildCopyQueries($entryIds) as $copyQuery) {
            foreach (self::findPairs($copyQuery, $userId) as $pair) {
                $copyIds[$pair['entryId']][$pair['copyId']] = $pair['copyId'];
            }
        }

        return array_map(self::sortIds(...), $copyIds);
    }

    /**
     * A copy counts whether or not the reader still follows its feed. Asking for some labels only would let SQLite walk
     * every removal of those labels instead of the entries.
     *
     * @param list<int> $entryIds
     *
     * @return array<int, list<int>> by entry id, the labels, of any user, taken off a copy of it
     */
    public function findLabelIdsTakenOffCopies(array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        $labelIdsByEntryId = [];
        foreach ($this->buildCopyQueries($entryIds) as $copyQuery) {
            /** @var list<array{entryId: int, labelId: int|string}> $rows */
            $rows = $copyQuery
                ->select('source.id AS entryId', 'IDENTITY(removal.label) AS labelId')
                ->join(EntryLabelRemoval::class, 'removal', 'ON', 'removal.entry = copy')
                ->getQuery()
                ->getArrayResult();
            foreach ($rows as $row) {
                $labelIdsByEntryId[$row['entryId']][] = (int) $row['labelId'];
            }
        }

        return $labelIdsByEntryId;
    }

    /**
     * One query per key, as in DuplicateCollapseDql: an OR of the keys loses their indexes.
     *
     * @param list<int> $entryIds
     *
     * @return list<QueryBuilder> each from the entries as `source` to their copies as `copy`
     */
    private function buildCopyQueries(array $entryIds): array
    {
        $copyQueries = [
            $this->buildSharedFieldQuery('canonicalItem'),
            $this->buildSharedFieldQuery('location.urlHash'),
            $this->buildCrossPostQuery(),
        ];
        foreach ($copyQueries as $copyQuery) {
            $copyQuery->where('source.id IN (:entryIds)')->setParameter('entryIds', $entryIds);
        }

        return $copyQueries;
    }

    private function buildSharedFieldQuery(string $sharedField): QueryBuilder
    {
        return $this->createSourceQuery()
            ->join(Entry::class, 'copy', 'ON', \sprintf('copy.%1$s = source.%1$s', $sharedField));
    }

    private function buildCrossPostQuery(): QueryBuilder
    {
        return $this->createSourceQuery()
            ->join('source.canonicalItem', 'sourceItem')
            ->join(CanonicalItem::class, 'copyItem', 'ON', 'copyItem.crossPostHash = sourceItem.crossPostHash')
            ->join(Entry::class, 'copy', 'ON', 'copy.canonicalItem = copyItem');
    }

    private function createSourceQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->from(Entry::class, 'source');
    }

    /** @return list<array{entryId: int, copyId: int}> */
    private static function findPairs(QueryBuilder $copyQuery, int $userId): array
    {
        /** @var list<array{entryId: int, copyId: int}> $pairs */
        $pairs = $copyQuery
            ->select('source.id AS entryId', 'copy.id AS copyId')
            ->join(Subscription::class, 'subscription', 'ON', 'subscription.feed = copy.feed')
            ->andWhere('subscription.user = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getArrayResult();

        return $pairs;
    }

    /**
     * @param array<int, int> $ids
     *
     * @return list<int>
     */
    private static function sortIds(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
