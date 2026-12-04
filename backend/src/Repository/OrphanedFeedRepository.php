<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Feed;
use App\Entity\Subscription;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/** Feeds nobody subscribes to; thread continuations go level by level, the rest through the FK cascade. */
final readonly class OrphanedFeedRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ThreadChainRepository $threadChains,
    ) {
    }

    /** @return list<int> */
    public function orphanIds(): array
    {
        /** @var list<int> $feedIds */
        $feedIds = $this->entityManager->createQuery(sprintf(
            'SELECT f.id FROM %s f WHERE %s',
            Feed::class,
            $this->hasNoSubscriberDql(),
        ))->getSingleColumnResult();

        return $feedIds;
    }

    /**
     * Locks the orphans first: a subscription racing in waits on its feed row instead of losing the feed's threads.
     *
     * @param list<int> $feedIds
     */
    public function deleteOrphansAmong(array $feedIds): int
    {
        return $this->entityManager->wrapInTransaction(function () use ($feedIds): int {
            $orphanIds = $this->lockOrphansAmong($feedIds);
            if ([] === $orphanIds) {
                return 0;
            }
            $this->threadChains->deleteContinuationsInFeeds($orphanIds);

            return $this->deleteFeedsWithoutSubscriber($orphanIds);
        });
    }

    /**
     * @param list<int> $feedIds
     *
     * @return list<int>
     */
    private function lockOrphansAmong(array $feedIds): array
    {
        /** @var list<int> $orphanIds */
        $orphanIds = $this->entityManager->createQuery(sprintf(
            'SELECT f.id FROM %s f WHERE f.id IN (:feedIds) AND %s',
            Feed::class,
            $this->hasNoSubscriberDql(),
        ))
            ->setParameter('feedIds', $feedIds)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getSingleColumnResult();

        return $orphanIds;
    }

    /**
     * Re-checks "no subscriber" inside the DELETE: a subscription racing in would otherwise die by the cascade.
     *
     * @param list<int> $feedIds
     */
    private function deleteFeedsWithoutSubscriber(array $feedIds): int
    {
        $affected = $this->entityManager->createQuery(sprintf(
            'DELETE FROM %s f WHERE f.id IN (:feedIds) AND %s',
            Feed::class,
            $this->hasNoSubscriberDql(),
        ))
            ->setParameter('feedIds', $feedIds)
            ->execute();

        return \is_int($affected) ? $affected : 0;
    }

    private function hasNoSubscriberDql(): string
    {
        return sprintf(
            'NOT EXISTS (SELECT s.id FROM %s s WHERE s.feed = f)',
            Subscription::class,
        );
    }
}
