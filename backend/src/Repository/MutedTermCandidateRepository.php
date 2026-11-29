<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MutedTermCandidateRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** 0 while no entry exists. */
    public function findNewestEntryId(): int
    {
        return (int) $this->entityManager->createQuery(sprintf('SELECT MAX(entry.id) FROM %s entry', Entry::class))
            ->getSingleScalarResult();
    }

    /**
     * @param list<int> $feedIds
     *
     * @return array<int, list<int>> keyed by feed id: the ids of its subscribers who mute at least one term
     */
    public function findMutingSubscriberIdsByFeedIds(array $feedIds): array
    {
        if ([] === $feedIds) {
            return [];
        }

        /** @var list<array{feedId: int|string, userId: int|string}> $rows */
        $rows = $this->entityManager->createQuery(sprintf(
            'SELECT IDENTITY(subscription.feed) AS feedId, IDENTITY(subscription.user) AS userId FROM %s subscription'
            . ' WHERE subscription.feed IN (:feedIds)'
            . ' AND EXISTS (SELECT 1 FROM %s term WHERE term.user = subscription.user)',
            Subscription::class,
            MutedTerm::class,
        ))
            ->setParameter('feedIds', $feedIds)
            ->getScalarResult();

        $subscriberIds = [];
        foreach ($rows as $row) {
            $subscriberIds[(int) $row['feedId']][] = (int) $row['userId'];
        }

        return $subscriberIds;
    }
}
