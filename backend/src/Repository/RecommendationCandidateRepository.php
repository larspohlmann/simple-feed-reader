<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\SavedSearchEntry;
use App\Entity\Subscription;
use App\Enum\InclusionSurface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/** The recommendation candidate pool, gated by the reader's For You subscriptions and named by their customTitle. */
final readonly class RecommendationCandidateRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DuplicateCollapseDql $collapse,
    ) {
    }

    /**
     * The newest entries since $since the reader has not favorited, kept, viewed, shared or liked, one copy per
     * duplicate group. Read entries stay eligible.
     *
     * @return list<TitledEntry>
     */
    public function newestPool(int $userId, \DateTimeImmutable $since, int $poolSize): array
    {
        $qb = $this->candidateQueryBuilder($userId)
            ->leftJoin(EntryState::class, 'es', 'ON', 'es.entry = e AND es.user = :user')
            ->orderBy('e.dates.effectiveDate', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setParameter('since', $since)
            ->setParameter('notInteracted', false, Types::BOOLEAN);

        $this->poolScope($qb, EntryAliases::primary());
        $this->collapse->apply($qb, CollapseScope::fromScope($this->poolScope(...)), $userId);
        $qb->setMaxResults($poolSize);

        return $this->titledEntries($qb);
    }

    /**
     * No unread filter, so a resumed run retries its exact snapshot; a pruned or unsubscribed entry drops out.
     *
     * @param non-empty-list<int> $entryIds
     *
     * @return list<TitledEntry>
     */
    public function forIds(int $userId, array $entryIds): array
    {
        $qb = $this->candidateQueryBuilder($userId)
            ->andWhere('e.id IN (:ids)')
            ->setParameter('ids', $entryIds);
        $this->restrictToResumable($qb);

        return $this->titledEntries($qb);
    }

    /**
     * @param non-empty-list<int> $entryIds
     *
     * @return array{total: int, oldest: ?string, newest: ?string}
     */
    public function span(int $userId, array $entryIds): array
    {
        $qb = $this->candidateQueryBuilder($userId)
            ->select(
                'COUNT(e.id) AS total',
                'MIN(e.dates.effectiveDate) AS oldest',
                'MAX(e.dates.effectiveDate) AS newest',
            )
            ->andWhere('e.id IN (:ids)')
            ->setParameter('ids', $entryIds);
        $this->restrictToResumable($qb);

        /** @var array{total: int, oldest: ?string, newest: ?string} $row */
        $row = $qb->getQuery()->getSingleResult();

        return $row;
    }

    private function restrictToResumable(QueryBuilder $qb): void
    {
        MutedEntryDql::restrict($qb, EntryAliases::primary());
        InclusionScopeDql::restrict($qb, EntryAliases::primary()->subscription, InclusionSurface::ForYou);
        ThreadRootDql::restrict($qb, EntryAliases::primary());
    }

    /** Shared by the outer query and the collapse semi-join, so the two cannot drift apart. */
    private function poolScope(QueryBuilder $inner, EntryAliases $aliases): void
    {
        InclusionScopeDql::restrict($inner, $aliases->subscription, InclusionSurface::ForYou);
        $inner->andWhere(\sprintf(
            '(%1$s.isFavorite = :notInteracted OR %1$s.isFavorite IS NULL)'
            . ' AND (%1$s.isKept = :notInteracted OR %1$s.isKept IS NULL)'
            . ' AND (%1$s.isViewed = :notInteracted OR %1$s.isViewed IS NULL)'
            . ' AND NOT %2$s AND NOT %3$s',
            $aliases->state,
            EntryShareDql::exists($aliases),
            EntryLikeDql::existsOnJoinedState($aliases),
        ));
        $inner->andWhere(\sprintf('%s.dates.effectiveDate >= :since', $aliases->entry));
        $inner->andWhere($this->buildNotHeldBySavedSearch($aliases->entry));
        ThreadRootDql::restrict($inner, $aliases);
        MutedEntryDql::restrict($inner, $aliases);
    }

    private function buildNotHeldBySavedSearch(string $entryAlias): string
    {
        $member = 'heldMember' . ucfirst($entryAlias);
        $search = 'heldSearch' . ucfirst($entryAlias);

        return \sprintf(
            'NOT EXISTS (SELECT 1 FROM %1$s %2$s JOIN %2$s.savedSearch %3$s'
            . ' WHERE %2$s.entry = %4$s AND %3$s.user = :user)',
            SavedSearchEntry::class,
            $member,
            $search,
            $entryAlias,
        );
    }

    private function candidateQueryBuilder(int $userId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('e', 'f', 's.customTitle AS customTitle')
            ->from(Entry::class, 'e')
            ->join('e.feed', 'f')
            ->join(Subscription::class, 's', 'ON', 's.feed = e.feed AND s.user = :user')
            ->setParameter('user', $userId);
    }

    /** @return list<TitledEntry> */
    private function titledEntries(QueryBuilder $qb): array
    {
        /** @var list<array{0: Entry, customTitle: ?string}> $rows the joined feed folds into the Entry graph */
        $rows = $qb->getQuery()->getResult();

        return array_map(
            static fn (array $row): TitledEntry => TitledEntry::fromEntry($row[0], $row['customTitle']),
            $rows,
        );
    }
}
