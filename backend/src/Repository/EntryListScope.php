<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\ORM\QueryBuilder;

/** One list request's scope, its feed group already resolved to subscription ids, for each query shape it reads. */
final readonly class EntryListScope
{
    /**
     * @param non-empty-list<int>|null $groupSubscriptionIds
     */
    public function __construct(
        private EntryScopePredicates $predicates,
        private ?array $groupSubscriptionIds,
    ) {
    }

    /**
     * @return \Closure(QueryBuilder, EntryAliases): void
     */
    public function buildFor(EntryQuery $query): \Closure
    {
        return function (QueryBuilder $qb, EntryAliases $aliases) use ($query): void {
            $this->predicates->applyList($qb, $aliases, $query);
            if ($this->groupSubscriptionIds !== null) {
                $this->predicates->inSubscriptions($qb, $aliases, $this->groupSubscriptionIds);
            }
        };
    }

    /** What the list folds its copies in; whether a cross-post leads its group is judged without the read filter. */
    public function buildCollapseScope(EntryQuery $query): CollapseScope
    {
        return CollapseScope::fromScopes($this->buildFor($query), $this->buildFor($query->withoutReadFilter()));
    }
}
