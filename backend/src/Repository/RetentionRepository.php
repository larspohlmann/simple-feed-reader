<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\EntryPlanHint;
use App\Doctrine\EntryPlanHintWalker;
use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Enum\RunStatus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/** The retention passes' queries; EntryPruner picks the feeds. */
final readonly class RetentionRepository
{
    private const int ID_CHUNK_SIZE = 500;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ThreadChainRepository $threadChains,
    ) {
    }

    /** @return list<int> */
    public function nonSocialFeedIdsFetchedBefore(\DateTimeImmutable $cutoff): array
    {
        return $this->feedIdsFetchedBefore($cutoff, 'f.network IS NULL');
    }

    /** @return list<int> */
    public function socialFeedIdsFetchedBefore(\DateTimeImmutable $cutoff): array
    {
        return $this->feedIdsFetchedBefore($cutoff, 'f.network IS NOT NULL');
    }

    /** @return list<int> */
    public function feedIdsOverCap(int $cap): array
    {
        $query = $this->entityManager->createQuery(sprintf(
            'SELECT IDENTITY(e.feed) FROM %s e WHERE %s GROUP BY e.feed HAVING COUNT(e.id) > :cap',
            Entry::class,
            ThreadRootDql::buildRootOnly('e'),
        ))->setParameter('cap', $cap);
        EntryPlanHintWalker::apply($query, EntryPlanHint::FeedRootWalk);
        /** @var list<int> $feedIds */
        $feedIds = $query->getSingleColumnResult();

        return $feedIds;
    }

    /** @return list<int> the feed's unprotected entries older than its `keep`-th newest */
    public function idsPastBoundary(int $feedId, int $keep): array
    {
        return self::readIds($this->deletablePastBoundary($feedId, $keep));
    }

    /** @return list<int> */
    public function staleIdsPastBoundary(int $feedId, int $keep, \DateTimeImmutable $cutoff): array
    {
        $query = $this->deletablePastBoundary($feedId, $keep)
            ?->andWhere('e.dates.createdAt < :cutoff')?->setParameter('cutoff', $cutoff);

        return self::readIds($query);
    }

    /** @return list<int> */
    public function savedFeedIds(): array
    {
        $qb = $this->entityManager->createQueryBuilder()->select('f.id')->from(Feed::class, 'f');
        SavedFeedDql::only($qb, 'f');

        return self::readIds($qb);
    }

    /** @return list<int> the saved feed's entries that nobody favourites, keeps, shares or hand-labels any more (#1666) */
    public function unsavedIdsInSavedFeed(int $feedId): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('e.id')
            ->from(Entry::class, 'e')
            ->where('e.feed = :feed')
            ->andWhere(ThreadRootDql::buildRootOnly('e'))
            ->setParameter('feed', $feedId);
        ProtectedEntryDql::exclude($qb, 'e');

        return self::readIds($qb);
    }

    /**
     * A protected entry is skipped: it may have been favourited, kept, shared or hand-labelled since its id was read.
     *
     * @param list<int> $ids
     *
     * @return list<int> the deleted ids
     */
    public function deleteUnprotectedEntries(array $ids): array
    {
        $deleted = [];
        foreach (array_chunk($ids, self::ID_CHUNK_SIZE) as $chunk) {
            $deleted = [...$deleted, ...$this->threadChains->deleteWithChains($this->findUnprotectedIds($chunk))];
        }

        return $deleted;
    }

    /** A completed run whose items were all pruned; pending and running runs legitimately have none yet. */
    public function deleteEmptyCompletedRuns(): void
    {
        $this->entityManager->createQuery(sprintf(
            'DELETE FROM %s r WHERE r.status = :completed AND NOT EXISTS (SELECT i.id FROM %s i WHERE i.run = r)',
            RecommendationRun::class,
            RecommendationItem::class,
        ))
            ->setParameter('completed', RunStatus::Completed)
            ->execute();
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function findUnprotectedIds(array $ids): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('e.id')
            ->from(Entry::class, 'e')
            ->where('e.id IN (:ids)')
            ->andWhere(ThreadRootDql::buildRootOnly('e'))
            ->setParameter('ids', $ids);
        ProtectedEntryDql::exclude($qb, 'e');

        return self::readIds($qb);
    }

    /** @return list<int> */
    private function feedIdsFetchedBefore(\DateTimeImmutable $cutoff, string $networkPredicate): array
    {
        /** @var list<int> $feedIds */
        $feedIds = $this->entityManager->createQuery(sprintf(
            'SELECT DISTINCT IDENTITY(e.feed) FROM %s e JOIN e.feed f WHERE %s AND e.dates.createdAt < :cutoff',
            Entry::class,
            $networkPredicate,
        ))
            ->setParameter('cutoff', $cutoff)
            ->getSingleColumnResult();

        return $feedIds;
    }

    /** Null when the feed holds no more than `keep` entries. */
    private function deletablePastBoundary(int $feedId, int $keep): ?QueryBuilder
    {
        $boundary = $this->rankBoundaryBeyond($feedId, $keep);
        if (null === $boundary) {
            return null;
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->select('e.id')
            ->from(Entry::class, 'e')
            ->where('e.feed = :feed')
            ->andWhere($this->pastBoundaryDql())
            ->andWhere(ThreadRootDql::buildRootOnly('e'))
            ->setParameter('feed', $feedId)
            ->setParameter('boundaryCreatedAt', $boundary->createdAt)
            ->setParameter('boundaryId', $boundary->id);
        ProtectedEntryDql::exclude($qb, 'e');

        return $qb;
    }

    /**
     * Ranks protected entries too, so they cannot shift the boundary. setFirstResult() walks `keep` rows of
     * idx_entry_feed_created and stops; a correlated COUNT re-scanned the whole feed per row (#384).
     */
    private function rankBoundaryBeyond(int $feedId, int $keep): ?EntryRankBoundary
    {
        /** @var list<array{createdAt: \DateTimeImmutable, id: int}> $rows */
        $rows = $this->entityManager->createQuery(sprintf(
            'SELECT e.dates.createdAt AS createdAt, e.id AS id FROM %s e
             WHERE e.feed = :feed AND %s
             ORDER BY e.dates.createdAt DESC, e.id DESC',
            Entry::class,
            ThreadRootDql::buildRootOnly('e'),
        ))
            ->setParameter('feed', $feedId)
            ->setFirstResult($keep - 1)
            ->setMaxResults(1)
            ->getResult();

        if ($rows === []) {
            return null;
        }

        return new EntryRankBoundary($rows[0]['createdAt'], $rows[0]['id']);
    }

    /** Strictly older than the boundary: a keyset range that idx_entry_feed_created serves. */
    private function pastBoundaryDql(): string
    {
        return '(e.dates.createdAt < :boundaryCreatedAt
                 OR (e.dates.createdAt = :boundaryCreatedAt AND e.id < :boundaryId))';
    }

    /** @return list<int> */
    private static function readIds(?QueryBuilder $query): array
    {
        if (null === $query) {
            return [];
        }

        /** @var list<int> $ids */
        $ids = $query->getQuery()->getSingleColumnResult();

        return $ids;
    }
}
