<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Rule;
use App\Entity\Subscription;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Repository\Exception\RecordNotFoundException;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Model\RuleModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Rule>
 */
final class RuleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Rule::class);
    }

    /** @return list<Rule> lowest id first */
    public function findForUser(int $userId): array
    {
        /** @var list<Rule> $rules */
        $rules = $this->createQueryBuilder('rule')
            ->addSelect('subscription')
            ->leftJoin('rule.subscriptions', 'subscription')
            ->where('IDENTITY(rule.user) = :user')
            ->setParameter('user', $userId)
            ->orderBy('rule.id')
            ->getQuery()
            ->getResult();

        return $rules;
    }

    /** @return list<Rule> the rules that chose it, lowest id first */
    public function findAllForSubscription(Subscription $subscription): array
    {
        /** @var list<Rule> $rules */
        $rules = $this->createQueryBuilder('rule')
            ->where(':subscription MEMBER OF rule.subscriptions')
            ->setParameter('subscription', $subscription)
            ->orderBy('rule.id')
            ->getQuery()
            ->getResult();

        return $rules;
    }

    /**
     * @param list<int> $userIds
     *
     * @return list<RuleModel> lowest id first
     */
    public function findModelsForUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        /**
         * @var list<array{
         *     id: int|string, userId: int|string, action: RuleAction, kind: RuleConditionKind, needle: string,
         *     allFeeds: bool, labelId: int|string|null,
         * }> $rows
         */
        $rows = $this->createQueryBuilder('rule')
            ->select(
                'rule.id AS id',
                'IDENTITY(rule.user) AS userId',
                'rule.action AS action',
                'rule.kind AS kind',
                'rule.normalizedTerm AS needle',
                'rule.allFeeds AS allFeeds',
                'IDENTITY(rule.label) AS labelId',
            )
            ->where('IDENTITY(rule.user) IN (:userIds)')
            ->setParameter('userIds', $userIds)
            ->orderBy('rule.id')
            ->getQuery()
            ->getArrayResult();

        $restricted = array_filter($rows, static fn (array $row): bool => !$row['allFeeds']);
        $feedIds = $this->findChosenFeedIds(
            array_values(array_map(static fn (array $row): int => (int) $row['id'], $restricted)),
        );

        return array_map(
            static fn (array $row): RuleModel => new RuleModel(
                (int) $row['id'],
                (int) $row['userId'],
                $row['action'],
                $row['kind'],
                $row['needle'],
                $row['allFeeds'] ? null : $feedIds[(int) $row['id']],
                null === $row['labelId'] ? null : (int) $row['labelId'],
            ),
            $rows,
        );
    }

    /**
     * @param list<int> $ruleIds
     *
     * @return array<int, list<int>> keyed by rule id, every one asked for; empty when its feeds are all gone
     */
    public function findChosenFeedIds(array $ruleIds): array
    {
        if ($ruleIds === []) {
            return [];
        }

        /** @var list<array{ruleId: int|string, feedId: int|string}> $rows */
        $rows = $this->createQueryBuilder('rule')
            ->select('rule.id AS ruleId', 'IDENTITY(subscription.feed) AS feedId')
            ->innerJoin('rule.subscriptions', 'subscription')
            ->where('rule.id IN (:ruleIds)')
            ->setParameter('ruleIds', $ruleIds)
            ->orderBy('rule.id')
            ->addOrderBy('subscription.id')
            ->getQuery()
            ->getScalarResult();

        $feedIds = array_fill_keys($ruleIds, []);
        foreach ($rows as $row) {
            $feedIds[(int) $row['ruleId']][] = (int) $row['feedId'];
        }

        return $feedIds;
    }

    public function countForUser(int $userId): int
    {
        return (int) $this->createQueryBuilder('rule')
            ->select('COUNT(rule.id)')
            ->where('IDENTITY(rule.user) = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function existsForUser(
        int $userId,
        RuleDefinitionModel $definition,
        string $normalizedTerm,
        ?int $excludedRuleId = null,
    ): bool {
        $query = $this->createQueryBuilder('rule')
            ->select('rule.id')
            ->where('IDENTITY(rule.user) = :user')
            ->andWhere('rule.action = :action')
            ->andWhere('rule.actionTargetId = :target')
            ->andWhere('rule.kind = :kind')
            ->andWhere('rule.normalizedTerm = :normalizedTerm')
            ->setParameter('user', $userId)
            ->setParameter('action', $definition->action)
            ->setParameter('target', $definition->labelId ?? 0)
            ->setParameter('kind', $definition->condition->kind)
            ->setParameter('normalizedTerm', $normalizedTerm)
            ->setMaxResults(1);
        if (null !== $excludedRuleId) {
            $query->andWhere('rule.id != :excluded')->setParameter('excluded', $excludedRuleId);
        }

        return null !== $query->getQuery()->getOneOrNullResult();
    }

    /**
     * As stored: a managed rule takes the stored values.
     *
     * @throws RecordNotFoundException also for a rule with another action than $action
     */
    public function requireOneForUser(int $userId, int $ruleId, ?RuleAction $action = null): Rule
    {
        $query = $this->createQueryBuilder('rule')
            ->where('rule.id = :id')
            ->andWhere('IDENTITY(rule.user) = :user')
            ->setParameter('id', $ruleId)
            ->setParameter('user', $userId);
        if (null !== $action) {
            $query->andWhere('rule.action = :action')->setParameter('action', $action);
        }
        $rule = $query->getQuery()->setHint(Query::HINT_REFRESH, true)->getOneOrNullResult();

        return $rule instanceof Rule ? $rule : throw new RecordNotFoundException('No such rule.');
    }

    /** Unlike find(), a managed rule takes the stored values and a deleted one gives null. */
    public function findStored(int $ruleId): ?Rule
    {
        $rule = $this->createQueryBuilder('rule')
            ->where('rule.id = :id')
            ->setParameter('id', $ruleId)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $rule instanceof Rule ? $rule : null;
    }

    /** @return list<int> lowest first */
    public function findBackfillingRuleIds(): array
    {
        /** @var list<int|string> $ruleIds */
        $ruleIds = $this->createQueryBuilder('rule')
            ->select('rule.id')
            ->where('rule.matchedUpToEntryId < rule.backfillCeilingEntryId')
            ->orderBy('rule.id')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ruleIds);
    }

    public function hasBackfilling(): bool
    {
        return [] !== $this->createQueryBuilder('rule')
            ->select('1')
            ->where('rule.matchedUpToEntryId < rule.backfillCeilingEntryId')
            ->setMaxResults(1)
            ->getQuery()
            ->getScalarResult();
    }

    public function hasRule(): bool
    {
        return ExistenceQuery::hasAnyRow($this->createQueryBuilder('rule')->select('rule.id'));
    }
}
