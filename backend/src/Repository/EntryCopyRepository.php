<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CanonicalItem;
use App\Entity\Entry;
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
        // One query per key, as in DuplicateCollapseDql: an OR of the keys loses their indexes.
        $copyQueries = [
            $this->buildSharedFieldQuery('canonicalItem'),
            $this->buildSharedFieldQuery('location.urlHash'),
            $this->buildCrossPostQuery(),
        ];
        foreach ($copyQueries as $copyQuery) {
            foreach (self::findPairs($copyQuery, $userId, $entryIds) as $pair) {
                $copyIds[$pair['entryId']][$pair['copyId']] = $pair['copyId'];
            }
        }

        return array_map(self::sortIds(...), $copyIds);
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
            ->select('source.id AS entryId', 'copy.id AS copyId')
            ->from(Entry::class, 'source');
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<array{entryId: int, copyId: int}>
     */
    private static function findPairs(QueryBuilder $copyQuery, int $userId, array $entryIds): array
    {
        /** @var list<array{entryId: int, copyId: int}> $pairs */
        $pairs = $copyQuery
            ->join(Subscription::class, 'subscription', 'ON', 'subscription.feed = copy.feed')
            ->where('source.id IN (:entryIds)')
            ->andWhere('subscription.user = :user')
            ->setParameter('entryIds', $entryIds)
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
