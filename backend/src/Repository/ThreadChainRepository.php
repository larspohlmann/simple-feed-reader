<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Service\Social\Social\Model\SelfReplyChainModel;
use App\Service\Social\Social\Model\ThreadPostModel;
use Doctrine\ORM\EntityManagerInterface;

/** A thread's parent links: a root's continuations have to go before it, MySQL cascades no deeper than 15 levels. */
final readonly class ThreadChainRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RowIds $rowIds,
        private LinkCardRepository $linkCards,
    ) {
    }

    /**
     * @param list<int> $rootIds
     *
     * @return array<int, list<ThreadPostModel>> by root id, only roots with a chain: each level's oldest child
     */
    public function findChainsByRootIds(array $rootIds): array
    {
        $chains = $this->findOldestChildChains($rootIds);
        $continuationIds = array_map(
            static fn (Entry $continuation): int => $continuation->requireId(),
            array_merge(...array_values($chains)),
        );
        $cards = $this->linkCards->contentsByEntryIds($continuationIds);

        return array_map(
            static fn (array $chain): array => array_map(
                static fn (Entry $continuation): ThreadPostModel => new ThreadPostModel(
                    $continuation->getUrl(),
                    $continuation->getPublishedAt(),
                    $continuation->getText()->getContentHtml() ?? '',
                    $continuation->getMedia(),
                    $cards[$continuation->requireId()][0] ?? null,
                ),
                $chain,
            ),
            $chains,
        );
    }

    /**
     * @param list<int> $rootIds
     *
     * @return list<int> the deleted ids, the deepest continuations first and the roots last
     */
    public function deleteWithChains(array $rootIds): array
    {
        $levels = [...$this->findDescendantLevelsDeepestFirst($rootIds), $rootIds];
        $this->deleteLevels($levels);

        return array_merge(...$levels);
    }

    /** @param list<int> $feedIds */
    public function deleteContinuationsInFeeds(array $feedIds): void
    {
        $this->deleteLevels($this->findLevelsDeepestFirst($this->findFirstContinuationIdsInFeeds($feedIds)));
    }

    /**
     * @param list<int> $rootIds
     *
     * @return list<int>
     */
    public function findDescendantIdsDeepestFirst(array $rootIds): array
    {
        return array_merge(...$this->findDescendantLevelsDeepestFirst($rootIds));
    }

    /** @return list<?string> */
    public function findDescendantUrlsDeepestFirst(Entry $root): array
    {
        $descendantIds = $this->findDescendantIdsDeepestFirst([$root->requireId()]);
        if ([] === $descendantIds) {
            return [];
        }

        /** @var list<array{id: int|string, url: ?string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e.id AS id', 'e.location.url AS url')
            ->from(Entry::class, 'e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $descendantIds)
            ->getQuery()
            ->getArrayResult();
        $urlsById = array_column($rows, 'url', 'id');

        return array_map(static fn (int $descendantId): ?string => $urlsById[$descendantId], $descendantIds);
    }

    /**
     * @param list<int> $rootIds
     *
     * @return array<int, list<string>> by feed id
     */
    public function findDescendantGuidsByFeed(array $rootIds): array
    {
        $descendantIds = $this->findDescendantIdsDeepestFirst($rootIds);
        if ([] === $descendantIds) {
            return [];
        }

        /** @var list<array{feedId: int|string, guid: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(e.feed) AS feedId', 'e.guid.value AS guid')
            ->from(Entry::class, 'e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $descendantIds)
            ->getQuery()
            ->getArrayResult();

        $guidsByFeed = [];
        foreach ($rows as $row) {
            $guidsByFeed[(int) $row['feedId']][] = $row['guid'];
        }

        return $guidsByFeed;
    }

    public function findInFeedByGuidHash(Feed $feed, string $guidHash): ?Entry
    {
        /** @var ?Entry $entry */
        $entry = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(Entry::class, 'e')
            ->where('e.feed = :feed')
            ->andWhere('e.guid.hash = :guidHash')
            ->setParameter('feed', $feed)
            ->setParameter('guidHash', $guidHash)
            ->getQuery()
            ->getOneOrNullResult();

        return $entry;
    }

    public function findInFeedByUrlHash(Feed $feed, string $urlHash): ?Entry
    {
        /** @var ?Entry $entry */
        $entry = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(Entry::class, 'e')
            ->where('e.feed = :feed')
            ->andWhere('e.location.urlHash = :urlHash')
            ->orderBy('e.id', 'ASC')
            ->setMaxResults(1)
            ->setParameter('feed', $feed)
            ->setParameter('urlHash', $urlHash)
            ->getQuery()
            ->getOneOrNullResult();

        return $entry;
    }

    /**
     * @param list<int> $rootIds
     *
     * @return array<int, list<Entry>> by root id
     */
    private function findOldestChildChains(array $rootIds): array
    {
        $rootIdsByTipId = array_combine($rootIds, $rootIds);
        $chains = [];
        for ($depth = 0; $depth < SelfReplyChainModel::MAX_REPLIES && [] !== $rootIdsByTipId; ++$depth) {
            $nextRootIdsByTipId = [];
            foreach ($this->findOldestChildByParentId(array_keys($rootIdsByTipId)) as $parentId => $child) {
                $rootId = $rootIdsByTipId[$parentId];
                $chains[$rootId][] = $child;
                $nextRootIdsByTipId[$child->requireId()] = $rootId;
            }
            $rootIdsByTipId = $nextRootIdsByTipId;
        }

        return $chains;
    }

    /**
     * @param list<int> $parentIds
     *
     * @return array<int, Entry> by parent id, the child published first, undated ones last, then the lowest id
     */
    private function findOldestChildByParentId(array $parentIds): array
    {
        /** @var list<array{0: Entry, parentId: int|string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e', 'IDENTITY(e.parent) AS parentId')
            ->addSelect('CASE WHEN e.dates.publishedAt IS NULL THEN 1 ELSE 0 END AS HIDDEN undated')
            ->from(Entry::class, 'e')
            ->where('e.parent IN (:parents)')
            ->orderBy('undated', 'ASC')
            ->addOrderBy('e.dates.publishedAt', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setParameter('parents', $parentIds)
            ->getQuery()
            ->getResult();

        $oldest = [];
        foreach ($rows as $row) {
            $oldest[(int) $row['parentId']] ??= $row[0];
        }

        return $oldest;
    }

    /**
     * One statement per level: a single DELETE may remove a parent before its child and cascade past the limit.
     *
     * @param list<int> $rootIds
     *
     * @return list<list<int>>
     */
    private function findDescendantLevelsDeepestFirst(array $rootIds): array
    {
        return $this->findLevelsDeepestFirst($this->findChildIds($rootIds));
    }

    /**
     * @param list<int> $firstLevel
     *
     * @return list<list<int>>
     */
    private function findLevelsDeepestFirst(array $firstLevel): array
    {
        $levels = [];
        for ($level = $firstLevel; [] !== $level; $level = $this->findChildIds($level)) {
            array_unshift($levels, $level);
        }

        return $levels;
    }

    /** @param list<list<int>> $levels */
    private function deleteLevels(array $levels): void
    {
        foreach ($levels as $level) {
            $this->rowIds->delete(Entry::class, $level);
        }
    }

    /**
     * @param list<int> $feedIds
     *
     * @return list<int> the continuations whose parent is a root
     */
    private function findFirstContinuationIdsInFeeds(array $feedIds): array
    {
        /** @var list<int> $continuationIds */
        $continuationIds = $this->entityManager->createQueryBuilder()
            ->select('e.id')
            ->from(Entry::class, 'e')
            ->join('e.parent', 'parent')
            ->where('e.feed IN (:feeds)')
            ->andWhere(ThreadRootDql::buildRootOnly('parent'))
            ->setParameter('feeds', $feedIds)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $continuationIds);
    }

    /**
     * @param list<int> $parentIds
     *
     * @return list<int>
     */
    private function findChildIds(array $parentIds): array
    {
        if ([] === $parentIds) {
            return [];
        }

        /** @var list<int> $childIds */
        $childIds = $this->entityManager->createQueryBuilder()
            ->select('e.id')
            ->from(Entry::class, 'e')
            ->where('e.parent IN (:parents)')
            ->setParameter('parents', $parentIds)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $childIds);
    }
}
