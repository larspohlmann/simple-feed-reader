<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\Subscription;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Copies share a canonical item or an address, as DuplicateCollapseDql folds them. A cross-post, which the lists fold
 * too, is a post of its own.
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
        foreach (['canonicalItem', 'location.urlHash'] as $sharedField) {
            foreach ($this->findPairs($userId, $entryIds, $sharedField) as $pair) {
                $copyIds[$pair['entryId']][$pair['copyId']] = $pair['copyId'];
            }
        }

        return array_map(self::sortIds(...), $copyIds);
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<array{entryId: int, copyId: int}>
     */
    private function findPairs(int $userId, array $entryIds, string $sharedField): array
    {
        /** @var list<array{entryId: int, copyId: int}> $pairs */
        $pairs = $this->entityManager->createQueryBuilder()
            ->select('source.id AS entryId', 'copy.id AS copyId')
            ->from(Entry::class, 'source')
            ->join(Entry::class, 'copy', 'ON', \sprintf('copy.%1$s = source.%1$s', $sharedField))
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
