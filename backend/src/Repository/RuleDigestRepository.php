<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\EntryPlanHint;
use App\Doctrine\EntryPlanHintWalker;
use App\Entity\Label;
use App\Entity\Rule;
use App\Enum\EntryView;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Rule>
 */
final class RuleDigestRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly EntryProjection $projection,
        private readonly EntryScopePredicates $scope,
        private readonly DuplicateCollapseDql $collapse,
    ) {
        parent::__construct($registry, Rule::class);
    }

    /** @return int the rows changed; MySQL counts none when the flag already had that value */
    public function changeDigestInclusion(int $userId, int $ruleId, bool $includeInDigest): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE rule SET include_in_digest = ? WHERE user_id = ? AND id = ?',
            [$includeInDigest, $userId, $ruleId],
            [Types::BOOLEAN, Types::INTEGER, Types::INTEGER],
        );
    }

    /** @return list<Label> the labels that rules in the digest set, each once, in the order of Labels */
    public function findIncludedLabels(int $userId): array
    {
        /** @var list<Label> $labels */
        $labels = $this->getEntityManager()->createQueryBuilder()
            ->select('l')
            ->from(Label::class, 'l')
            ->andWhere('IDENTITY(l.user) = :user')->setParameter('user', $userId)
            ->andWhere(\sprintf(
                'EXISTS (SELECT 1 FROM %s rule WHERE rule.label = l AND rule.includeInDigest = true)',
                Rule::class,
            ))
            ->orderBy('l.position', 'ASC')
            ->addOrderBy('l.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $labels;
    }

    /**
     * The label's unread posts newer than $since that a rule in the digest labelled, newest first.
     *
     * @return list<int>
     */
    public function findUnreadIdsForLabel(int $userId, int $labelId, \DateTimeImmutable $since): array
    {
        $folder = new EntryQuery($userId, EntryView::Labeled)->withLabelScope(LabelScope::forLabel($labelId));
        $listScope = new EntryListScope($this->scope, null);
        $byDigestRule = static function (QueryBuilder $qb, EntryAliases $aliases): void {
            $qb->andWhere(EntryLabelDql::buildDigestRuleCondition($aliases));
        };

        $qb = $this->projection->unreadEntriesQueryBuilder($userId)
            ->select('e.id')
            ->andWhere('e.dates.effectiveDate > :since')
            ->setParameter('since', $since);
        $listScope->buildFor($folder)($qb, EntryAliases::primary());
        $byDigestRule($qb, EntryAliases::primary());
        $this->collapse->apply(
            $qb,
            $listScope->buildCollapseScope($folder->withUnreadOnly())->withCondition($byDigestRule),
            $userId,
        );

        $query = $this->projection->newestFirst($qb)->getQuery();
        EntryPlanHintWalker::apply($query, EntryPlanHint::FoldKeyLookup);
        /** @var list<array{id: int}> $rows */
        $rows = $query->getScalarResult();

        return $this->projection->toIds($rows);
    }
}
