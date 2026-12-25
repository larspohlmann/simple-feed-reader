<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Enum\EntryView;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;

final readonly class EpubSelectionRepository
{
    public function __construct(
        private EntryScopePredicates $predicates,
        private DuplicateCollapseDql $collapse,
        private EntryProjection $projection,
    ) {
    }

    /**
     * @return list<int> newest effectiveDate first, then highest id
     */
    public function findNewestIds(EntryQuery $query, ?\DateTimeImmutable $since, int $limit): array
    {
        $listScope = new EntryListScope($this->predicates, null);
        $collapseScope = $listScope->buildCollapseScope($query);
        $qb = $this->projection->subscribedEntriesQueryBuilder($query->userId)
            ->leftJoin(EntryState::class, 'es', 'ON', 'es.entry = e AND es.user = :user')
            ->leftJoin(EntryShare::class, 'esh', 'ON', 'esh.entry = e AND esh.user = :user')
            ->select('e.id')
            ->setMaxResults($limit);
        $this->projection->newestFirst($qb);
        $listScope->buildFor($query)($qb, EntryAliases::primary());
        $this->startFromMarks($qb, $query->view);
        if ($since !== null) {
            $isRecent = static function (QueryBuilder $qb, EntryAliases $aliases): void {
                $qb->andWhere($aliases->entry . '.dates.effectiveDate >= :since');
            };
            $isRecent($qb, EntryAliases::primary());
            $qb->setParameter('since', $since, Types::DATETIME_IMMUTABLE);
            $collapseScope = $collapseScope->withCondition($isRecent);
        }
        $this->collapse->apply($qb, $collapseScope, $query->userId);

        return $this->projection->scalarIds($qb);
    }

    /** Without this list of candidates SQLite reads every subscribed entry for a handful of marks (500 ms, not 5). */
    private function startFromMarks(QueryBuilder $qb, EntryView $view): void
    {
        $markedAt = match ($view) {
            EntryView::Favorites => 'favoritedAt',
            EntryView::Kept => 'keptAt',
            default => null,
        };
        if ($markedAt === null) {
            return;
        }
        $qb->andWhere(\sprintf(
            'e.id IN (SELECT IDENTITY(candidateMark.entry) FROM %s candidateMark'
            . ' WHERE candidateMark.user = :user AND candidateMark.%s IS NOT NULL)',
            EntryState::class,
            $markedAt,
        ));
    }
}
