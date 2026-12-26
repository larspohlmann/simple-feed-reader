<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\EntryPlanHint;
use App\Doctrine\EntryPlanHintWalker;
use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\YourStreamEntry;
use App\Enum\InclusionSurface;
use App\Service\Curation\YourStream\Model\YourStreamTallyModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Your stream's list and mark-read reads: the entries the sweep matched for the caller that MutedEntryDql does not
 * leave out, while the subscription, its network and its tags are switched in for Your stream.
 *
 * @extends ServiceEntityRepository<Entry>
 */
final class YourStreamEntryRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly EntryListRowHydrator $rowHydrator,
        private readonly DuplicateCollapseDql $collapse,
        private readonly EntryProjection $projection,
        private readonly EntryDuplicateAttacher $duplicates,
    ) {
        parent::__construct($registry, Entry::class);
    }

    /** @return list<EntryListRow> */
    public function listMembers(int $userId, EntryListPage $page): array
    {
        $ordering = $page->ordering();
        $qb = $this->projection->orderedBy($this->projection->rowQueryBuilder($userId), $ordering)
            ->setMaxResults($page->limit);
        $this->restrictToMembers($qb, $this->foldingScope(), $userId);

        if ($page->onlyUnread) {
            $qb->andWhere(UnreadDql::predicate())->setParameter('notHidden', false, Types::BOOLEAN);
        }

        $this->projection->applyCursor($qb, $page->cursor, $ordering);

        /** @var list<array<array-key, mixed>> $rows */
        $rows = $this->buildMemberQuery($qb)->getResult();

        return $this->duplicates->attachFoldedShares(
            $this->rowHydrator->hydrateRows($rows),
            $this->foldingScope(),
            $userId,
        );
    }

    /** @return list<int> */
    public function findUnreadMemberIdsUpTo(int $userId, \DateTimeImmutable $until): array
    {
        $qb = $this->projection->unreadEntriesQueryBuilder($userId)
            ->select('e.id')
            ->andWhere('e.dates.effectiveDate <= :until')
            ->andWhere(EntryPlanHint::STREAM_MEMBER_DQL_ALIAS . '.matchedAt <= :until')
            ->setParameter('until', $until);
        $this->restrictToMembers($qb, $this->memberScope(), $userId);

        /** @var list<array{id: int}> $rows */
        $rows = $this->buildMemberQuery($qb)->getScalarResult();

        return $this->projection->toIds($rows);
    }

    public function countMembersAndUnread(int $userId): YourStreamTallyModel
    {
        $qb = $this->projection->subscribedEntriesQueryBuilder($userId)
            ->select('COUNT(e.id) AS entryCount')
            ->addSelect(\sprintf('SUM(CASE WHEN %s THEN 1 ELSE 0 END) AS unreadCount', UnreadDql::predicate()))
            ->leftJoin(EntryState::class, 'es', 'ON', 'es.entry = e AND es.user = :user')
            ->setParameter('notHidden', false, Types::BOOLEAN);
        $this->restrictToMembers($qb, $this->foldingScope(), $userId);

        /** @var array{entryCount: int|string, unreadCount: int|string|null} $row */
        $row = $this->buildMemberQuery($qb)->getSingleResult();

        return YourStreamTallyModel::available((int) $row['unreadCount'], (int) $row['entryCount']);
    }

    /** @return Query<mixed, mixed> */
    private function buildMemberQuery(QueryBuilder $qb): Query
    {
        $query = $qb->getQuery();
        EntryPlanHintWalker::apply($query, EntryPlanHint::StreamMemberWalk);

        return $query;
    }

    /** A join, not EXISTS: SQLite cannot start from an EXISTS and reads every entry of a short stream (#3165). */
    private function restrictToMembers(QueryBuilder $qb, CollapseScope $scope, int $userId): void
    {
        $member = EntryPlanHint::STREAM_MEMBER_DQL_ALIAS;
        $qb->join(
            YourStreamEntry::class,
            $member,
            'ON',
            \sprintf('%1$s.entry = e AND %1$s.user = :user', $member),
        );
        $this->restrictToVisible($qb, EntryAliases::primary());
        $this->collapse->apply($qb, $scope, $userId);
    }

    /** Without the article fold: mark-read must reach the posts it hides. */
    private function memberScope(): CollapseScope
    {
        return CollapseScope::fromScope($this->applyMembership(...));
    }

    private function foldingScope(): CollapseScope
    {
        return $this->memberScope()->withArticleFold();
    }

    private function applyMembership(QueryBuilder $qb, EntryAliases $aliases): void
    {
        $member = 'streamMember' . ucfirst($aliases->entry);
        $qb->andWhere(\sprintf(
            'EXISTS (SELECT 1 FROM %s %s WHERE %s.entry = %s AND %s.user = :user)',
            YourStreamEntry::class,
            $member,
            $member,
            $aliases->entry,
            $member,
        ));
        $this->restrictToVisible($qb, $aliases);
    }

    private function restrictToVisible(QueryBuilder $qb, EntryAliases $aliases): void
    {
        InclusionScopeDql::restrict($qb, $aliases->subscription, InclusionSurface::YourStream);
        MutedEntryDql::restrict($qb, $aliases);
        ThreadRootDql::restrict($qb, $aliases);
    }
}
