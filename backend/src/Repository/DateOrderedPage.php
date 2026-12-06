<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\EntryPlanHint;
use App\Doctrine\EntryPlanHintWalker;
use App\Enum\ListOrder;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;

/**
 * Runs a list page; one subscription's chronological page walks its feed's root index, a chronological fan-in is
 * walked hinted inside a window. A short window falls back unhinted, except an all/unread scope beyond the window,
 * which first tries a wider window or, too big to sort, the full walk.
 */
final readonly class DateOrderedPage
{
    public const int DEFAULT_WINDOW_SIZE = 2000;
    public const int DEFAULT_WIDE_WINDOW_SIZE = 20000;
    public const int DEFAULT_PLAIN_SCOPE_LIMIT = 20000;

    public function __construct(
        private int $windowSize = self::DEFAULT_WINDOW_SIZE,
        private int $wideWindowSize = self::DEFAULT_WIDE_WINDOW_SIZE,
        private int $plainScopeLimit = self::DEFAULT_PLAIN_SCOPE_LIMIT,
    ) {
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    public function rows(EntryQuery $query, DateOrderedQueries $queries): array
    {
        if ($query->isDateOrderedSubscription()) {
            return $this->hintedResult(($queries->page)(), EntryPlanHint::FeedRootWalk);
        }
        if (!$query->isDateOrderedFanIn()) {
            return $this->plainResult(($queries->page)());
        }

        return $this->hintedWindow($query, $queries, $this->windowSize) ?? $this->fallbackRows($query, $queries);
    }

    /**
     * A page no window can bound, such as a search: hinted only for a scope too big to sort, as fallbackRows() decides.
     * SQLite takes no hint, so it runs the page without asking how big the scope is.
     *
     * @param \Closure(): QueryBuilder $scopeProbe
     *
     * @return list<array<array-key, mixed>>
     */
    public function unwindowedRows(QueryBuilder $page, \Closure $scopeProbe): array
    {
        if (!DatabasePlatform::isMySql($page->getEntityManager()->getConnection())) {
            return $this->plainResult($page);
        }
        if ($this->scopeReaches($scopeProbe, $this->plainScopeLimit)) {
            return $this->hintedResult($page);
        }

        return $this->plainResult($page);
    }

    /**
     * The hinted page inside a window of $windowSize rows, or null when that window holds less than a page.
     *
     * @return list<array<array-key, mixed>>|null
     */
    private function hintedWindow(EntryQuery $query, DateOrderedQueries $queries, int $windowSize): ?array
    {
        $windowEdge = $this->windowEdge($queries->windowProbe, $windowSize);
        if ($windowEdge === null) {
            return $this->hintedResult(($queries->page)());
        }

        $windowed = $this->hintedResult($this->windowed(($queries->page)(), $windowEdge, $query->order));

        return \count($windowed) === $query->limit ? $windowed : null;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function fallbackRows(EntryQuery $query, DateOrderedQueries $queries): array
    {
        if ($query->isNarrowed() || !$this->scopeReaches($queries->scopeProbe, $this->windowSize)) {
            return $this->plainResult(($queries->page)());
        }
        if ($this->scopeReaches($queries->scopeProbe, $this->plainScopeLimit)) {
            return $this->hintedResult(($queries->page)());
        }

        return $this->hintedWindow($query, $queries, $this->wideWindowSize) ?? $this->plainResult(($queries->page)());
    }

    /**
     * @param \Closure(): QueryBuilder $scopeProbe
     */
    private function scopeReaches(\Closure $scopeProbe, int $entryCount): bool
    {
        $beyondTheCount = $scopeProbe()
            ->setFirstResult($entryCount)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $beyondTheCount !== null;
    }

    /**
     * The effectiveDate $windowSize rows beyond the cursor in the page's own order, or null when fewer lie beyond it.
     *
     * @param \Closure(): QueryBuilder $windowProbe
     */
    private function windowEdge(\Closure $windowProbe, int $windowSize): ?\DateTimeImmutable
    {
        /** @var array{effectiveDate: \DateTimeImmutable}|null $pivot */
        $pivot = $windowProbe()
            ->setFirstResult($windowSize)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $pivot === null ? null : $pivot['effectiveDate'];
    }

    private function windowed(QueryBuilder $pageQuery, \DateTimeImmutable $windowEdge, ListOrder $order): QueryBuilder
    {
        return $pageQuery
            ->andWhere(\sprintf('e.dates.effectiveDate %s :windowEdge', $order->atOrBefore()))
            ->setParameter('windowEdge', $windowEdge, Types::DATETIME_IMMUTABLE);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function hintedResult(QueryBuilder $qb, EntryPlanHint $planHint = EntryPlanHint::DateOrderedWalk): array
    {
        $query = $qb->getQuery();
        EntryPlanHintWalker::apply($query, $planHint);

        /** @var list<array<array-key, mixed>> $rows */
        $rows = $query->getResult();

        return $rows;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function plainResult(QueryBuilder $qb): array
    {
        /** @var list<array<array-key, mixed>> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }
}
