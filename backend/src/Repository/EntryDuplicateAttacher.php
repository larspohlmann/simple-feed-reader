<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\EntryPlanHint;
use App\Doctrine\EntryPlanHintWalker;
use App\Entity\Entry;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;

/** Gives a page's surviving rows the in-scope copies the collapse hid, their cross-posts and their article's posts. */
final readonly class EntryDuplicateAttacher
{
    public function __construct(
        private EntryProjection $projection,
        private EntryListRowHydrator $rowHydrator,
    ) {
    }

    /**
     * Attach to each survivor the in-scope copies the collapse hid, so a card can
     * name them, then its cross-posts. One extra query per key and page over the
     * same scope, minus the collapse and the cursor.
     *
     * @param list<EntryListRow> $survivors
     *
     * @return list<EntryListRow>
     */
    public function attachDuplicates(array $survivors, CollapseScope $scope, int $userId): array
    {
        $hashes = self::collectKeys(
            $survivors,
            static fn (Entry $entry): ?string => $entry->getLocation()->getUrlHash(),
        );
        $itemIds = self::collectKeys(
            $survivors,
            static fn (Entry $entry): ?int => $entry->getCanonicalItemId(),
        );
        $crossPostHashes = self::collectKeys(
            $survivors,
            static fn (Entry $entry): ?string => $entry->getCanonicalItem()?->getCrossPostHash(),
        );
        if ($hashes === [] && $itemIds === [] && $crossPostHashes === []) {
            return $survivors;
        }

        $survivorIds = EntryListRow::collectEntryIds($survivors);
        $buildCopiesQuery = fn (\Closure $applyScope): QueryBuilder => $this->buildCopiesQuery(
            $applyScope,
            $userId,
            $survivorIds,
        );
        $copiesByHash = $hashes === [] ? [] : $this->findCopiesByUrlHash($buildCopiesQuery($scope->copies), $hashes);
        $copiesByItem = $itemIds === [] ? [] : $this->findCopiesByItem($buildCopiesQuery($scope->copies), $itemIds);
        $crossPostsByHash = $crossPostHashes === []
            ? []
            : $this->findCrossPosts($buildCopiesQuery($scope->crossPosts), $crossPostHashes, $itemIds);

        return array_map(
            static fn (EntryListRow $row): EntryListRow => self::attachCrossPosts(
                self::attachCopies($row, $copiesByHash, $copiesByItem),
                $crossPostsByHash,
            ),
            $survivors,
        );
    }

    /**
     * Attach to each outlet survivor the posts the article fold hid under it, newest first.
     *
     * @param list<EntryListRow> $survivors
     *
     * @return list<EntryListRow>
     */
    public function attachFoldedShares(array $survivors, CollapseScope $scope, int $userId): array
    {
        if (!$scope->foldsArticles) {
            return $survivors;
        }
        $articleHashes = self::collectKeys($survivors, self::readOutletArticleHash(...));
        if ($articleHashes === []) {
            return $survivors;
        }

        $query = $this->buildScopedRowQuery($scope->copies, $userId)
            ->andWhere('e.location.articleHash IN (:articleHashes)')
            ->andWhere('f.network IS NOT NULL')
            ->setParameter('articleHashes', $articleHashes)
            ->orderBy('e.dates.publishedAt', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->getQuery();
        EntryPlanHintWalker::apply($query, EntryPlanHint::ArticleShareLookup);
        $survivorIds = array_flip(EntryListRow::collectEntryIds($survivors));
        $sharesByHash = $this->groupCopies(
            $query,
            static fn (Entry $entry): ?string => isset($survivorIds[$entry->requireId()])
                ? null
                : self::readArticleHash($entry),
        );

        return array_map(
            static function (EntryListRow $row) use ($sharesByHash): EntryListRow {
                $articleHash = self::readOutletArticleHash($row->entry);
                $shares = $articleHash === null ? [] : $sharesByHash[$articleHash] ?? [];

                return $shares === [] ? $row : $row->withFoldedShares($shares);
            },
            $survivors,
        );
    }

    /**
     * @param \Closure(QueryBuilder, EntryAliases): void $applyScope
     * @param list<int>                                  $survivorIds
     */
    private function buildCopiesQuery(\Closure $applyScope, int $userId, array $survivorIds): QueryBuilder
    {
        return $this->buildScopedRowQuery($applyScope, $userId)
            ->andWhere('e.id NOT IN (:survivorIds)')
            ->setParameter('survivorIds', $survivorIds);
    }

    /**
     * @param \Closure(QueryBuilder, EntryAliases): void $applyScope
     */
    private function buildScopedRowQuery(\Closure $applyScope, int $userId): QueryBuilder
    {
        $qb = $this->projection->rowQueryBuilder($userId);
        $applyScope($qb, EntryAliases::primary());

        return $qb;
    }

    private static function readArticleHash(Entry $entry): ?string
    {
        return $entry->getLocation()->getArticleHash();
    }

    private static function readOutletArticleHash(Entry $entry): ?string
    {
        return $entry->getFeed()->isFromAnOutlet() ? self::readArticleHash($entry) : null;
    }

    /**
     * @param list<string> $hashes
     *
     * @return array<string, list<EntryListRow>>
     */
    private function findCopiesByUrlHash(QueryBuilder $qb, array $hashes): array
    {
        $query = $qb->andWhere('e.location.urlHash IN (:dupHashes)')->setParameter('dupHashes', $hashes)->getQuery();
        EntryPlanHintWalker::apply($query, EntryPlanHint::DuplicateLookup);

        return $this->groupCopies($query, static fn (Entry $entry): ?string => $entry->getLocation()->getUrlHash());
    }

    /**
     * @param list<int> $itemIds
     *
     * @return array<int, list<EntryListRow>>
     */
    private function findCopiesByItem(QueryBuilder $qb, array $itemIds): array
    {
        $query = $qb->andWhere('e.canonicalItem IN (:dupItems)')->setParameter('dupItems', $itemIds)->getQuery();

        return $this->groupCopies($query, static fn (Entry $entry): ?int => $entry->getCanonicalItemId());
    }

    /**
     * @param list<string> $hashes
     * @param list<int>    $survivorItemIds
     *
     * @return array<string, list<EntryListRow>>
     */
    private function findCrossPosts(QueryBuilder $qb, array $hashes, array $survivorItemIds): array
    {
        $query = $qb->andWhere('ci.crossPostHash IN (:crossPostHashes)')
            ->andWhere('e.canonicalItem NOT IN (:survivorItemIds)')
            ->setParameter('crossPostHashes', $hashes)
            ->setParameter('survivorItemIds', $survivorItemIds)
            ->orderBy('e.dates.publishedAt', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery();

        return $this->groupCopies(
            $query,
            static fn (Entry $entry): ?string => $entry->getCanonicalItem()?->getCrossPostHash(),
        );
    }

    /**
     * @template TKey of array-key
     *
     * @param Query<null, mixed> $query
     * @param \Closure(Entry): ?TKey $groupKey
     *
     * @return array<TKey, list<EntryListRow>>
     */
    private function groupCopies(Query $query, \Closure $groupKey): array
    {
        /** @var list<array<array-key, mixed>> $rows */
        $rows = $query->getResult();
        $copies = [];
        foreach ($this->rowHydrator->hydrateRows($rows) as $copy) {
            $key = $groupKey($copy->entry);
            if ($key !== null) {
                $copies[$key][] = $copy;
            }
        }

        return $copies;
    }

    /**
     * @param array<string, list<EntryListRow>> $copiesByHash
     * @param array<int, list<EntryListRow>>    $copiesByItem
     */
    private static function attachCopies(EntryListRow $row, array $copiesByHash, array $copiesByItem): EntryListRow
    {
        $copies = [];
        $hash = $row->entry->getLocation()->getUrlHash();
        $itemId = $row->entry->getCanonicalItemId();
        $found = [
            ...($hash === null ? [] : $copiesByHash[$hash] ?? []),
            ...($itemId === null ? [] : $copiesByItem[$itemId] ?? []),
        ];
        foreach ($found as $copy) {
            $copies[$copy->entry->requireId()] ??= $copy;
        }

        return $copies === [] ? $row : $row->withDuplicates(array_values($copies));
    }

    /**
     * @param array<string, list<EntryListRow>> $crossPostsByHash
     */
    private static function attachCrossPosts(EntryListRow $row, array $crossPostsByHash): EntryListRow
    {
        $hash = $row->entry->getCanonicalItem()?->getCrossPostHash();
        if ($hash === null || !isset($crossPostsByHash[$hash])) {
            return $row;
        }
        $pills = [];
        foreach ($crossPostsByHash[$hash] as $crossPost) {
            $itemId = $crossPost->entry->getCanonicalItemId();
            if ($itemId !== null) {
                $pills[$itemId] ??= $crossPost;
            }
        }

        return $row->withDuplicates([...$row->duplicates, ...array_values($pills)]);
    }

    /**
     * @template TKey of int|string
     *
     * @param list<EntryListRow>          $rows
     * @param callable(Entry): (TKey|null) $readKey
     *
     * @return list<TKey>
     */
    private static function collectKeys(array $rows, callable $readKey): array
    {
        $keys = [];
        foreach ($rows as $row) {
            $key = $readKey($row->entry);
            if ($key !== null) {
                $keys[$key] = $key;
            }
        }

        return array_values($keys);
    }
}
