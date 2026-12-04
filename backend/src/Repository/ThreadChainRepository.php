<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\EntryMedia;
use App\Entity\Feed;
use App\Service\Social\Social\Model\SelfReplyChainModel;
use App\Service\Social\Social\Model\ThreadPostModel;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @phpstan-type ContinuationRow array{
 *     id: int,
 *     parentId: int|string,
 *     url: ?string,
 *     publishedAt: ?\DateTimeImmutable,
 *     contentHtml: ?string,
 *     media: list<array<string, mixed>>|null,
 * }
 */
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
        $cards = $this->linkCards->contentsByEntryIds(array_column(array_merge(...array_values($chains)), 'id'));

        return array_map(
            static fn (array $chain): array => array_map(
                static fn (array $continuation): ThreadPostModel => new ThreadPostModel(
                    $continuation['url'],
                    $continuation['publishedAt'],
                    $continuation['contentHtml'] ?? '',
                    EntryMedia::readMedia($continuation['media']),
                    $cards[$continuation['id']][0] ?? null,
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
        return $this->deleteWithDescendants($rootIds, $this->findDescendantLevelsDeepestFirst($rootIds));
    }

    /**
     * @param list<int>       $rootIds
     * @param list<list<int>> $descendantLevels the roots' continuations as findDescendantLevelsDeepestFirst lists them
     *
     * @return list<int> the deleted ids, the deepest continuations first and the roots last
     */
    public function deleteWithDescendants(array $rootIds, array $descendantLevels): array
    {
        $levels = [...$descendantLevels, $rootIds];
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
     * @return list<list<int>>
     */
    public function findDescendantLevelsDeepestFirst(array $rootIds): array
    {
        return $this->findLevelsDeepestFirst($this->findChildIds($rootIds));
    }

    /** @return list<?string> */
    public function findDescendantUrlsDeepestFirst(Entry $root): array
    {
        $descendantIds = array_merge(...$this->findDescendantLevelsDeepestFirst([$root->requireId()]));
        /** @var list<array{id: int|string, url: ?string}> $rows */
        $rows = $this->findColumnsByIds($descendantIds, 'e.id AS id', 'e.location.url AS url');
        $urlsById = array_column($rows, 'url', 'id');

        return array_map(static fn (int $descendantId): ?string => $urlsById[$descendantId], $descendantIds);
    }

    /**
     * @param list<int> $entryIds
     *
     * @return array<int, list<string>> by feed id
     */
    public function findGuidsByFeed(array $entryIds): array
    {
        /** @var list<array{feedId: int|string, guid: string}> $rows */
        $rows = $this->findColumnsByIds($entryIds, 'IDENTITY(e.feed) AS feedId', 'e.guid.value AS guid');
        $guidsByFeed = [];
        foreach ($rows as $row) {
            $guidsByFeed[(int) $row['feedId']][] = $row['guid'];
        }

        return $guidsByFeed;
    }

    /**
     * @param list<string> $urlHashes
     *
     * @return array<string, Entry> by url hash, the lowest id where several share one
     */
    public function findInFeedByUrlHashes(Feed $feed, array $urlHashes): array
    {
        if ([] === $urlHashes) {
            return [];
        }

        /** @var list<array{0: Entry, urlHash: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e', 'e.location.urlHash AS urlHash')
            ->from(Entry::class, 'e')
            ->where('e.feed = :feed')
            ->andWhere('e.location.urlHash IN (:urlHashes)')
            ->orderBy('e.id', 'ASC')
            ->setParameter('feed', $feed)
            ->setParameter('urlHashes', $urlHashes)
            ->getQuery()
            ->getResult();

        $byUrlHash = [];
        foreach ($rows as $row) {
            $byUrlHash[$row['urlHash']] ??= $row[0];
        }

        return $byUrlHash;
    }

    /**
     * @param list<int> $rootIds
     *
     * @return array<int, list<ContinuationRow>> by root id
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
                $nextRootIdsByTipId[$child['id']] = $rootId;
            }
            $rootIdsByTipId = $nextRootIdsByTipId;
        }

        return $chains;
    }

    /**
     * @param list<int> $parentIds
     *
     * @return array<int, ContinuationRow> by parent id, the child published first, undated last, then the lowest id
     */
    private function findOldestChildByParentId(array $parentIds): array
    {
        /** @var list<ContinuationRow> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e.id AS id', 'IDENTITY(e.parent) AS parentId', 'e.location.url AS url')
            ->addSelect('e.dates.publishedAt AS publishedAt', 'e.text.contentHtml AS contentHtml')
            ->addSelect('e.mediaSet.media AS media')
            ->addSelect('CASE WHEN e.dates.publishedAt IS NULL THEN 1 ELSE 0 END AS HIDDEN undated')
            ->from(Entry::class, 'e')
            ->where('e.parent IN (:parents)')
            ->orderBy('undated', 'ASC')
            ->addOrderBy('e.dates.publishedAt', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setParameter('parents', $parentIds)
            ->getQuery()
            ->getArrayResult();

        $oldest = [];
        foreach ($rows as $row) {
            $oldest[(int) $row['parentId']] ??= $row;
        }

        return $oldest;
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<array<string, mixed>>
     */
    private function findColumnsByIds(array $entryIds, string ...$columns): array
    {
        if ([] === $entryIds) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select(...$columns)
            ->from(Entry::class, 'e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $entryIds)
            ->getQuery()
            ->getArrayResult();

        return $rows;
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

    /**
     * One statement per level, deepest first: MySQL cascades no deeper than 15 levels.
     *
     * @param list<list<int>> $levels
     */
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
        return $this->rowIds->selectedBy(
            $this->entityManager->createQueryBuilder()
                ->from(Entry::class, 'e')
                ->join('e.parent', 'parent')
                ->where('e.parent IS NOT NULL')
                ->andWhere(ThreadRootDql::buildRootOnly('parent'))
                ->andWhere('e.feed IN (:feeds)')
                ->setParameter('feeds', $feedIds),
        );
    }

    /**
     * @param list<int> $parentIds
     *
     * @return list<int>
     */
    public function findChildIds(array $parentIds): array
    {
        if ([] === $parentIds) {
            return [];
        }

        return $this->rowIds->selectedBy(
            $this->entityManager->createQueryBuilder()
                ->from(Entry::class, 'e')
                ->where('e.parent IN (:parents)')
                ->setParameter('parents', $parentIds),
        );
    }
}
