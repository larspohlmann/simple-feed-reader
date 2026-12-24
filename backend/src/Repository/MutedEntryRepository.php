<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\BulkInsert;
use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\MutedEntry;
use App\Entity\Subscription;
use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\Model\RuleMatchModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MutedEntry>
 */
final class MutedEntryRepository extends ServiceEntityRepository
{
    private const int INSERT_CHUNK_SIZE = 500;

    private const int ID_CHUNK_SIZE = 500;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MutedEntry::class);
    }

    /**
     * Stores each (user, entry) pair once, with the first rule that names it, here or in an earlier call.
     *
     * @param list<RuleMatchModel> $matches
     *
     * @return int the rows written
     */
    public function insertMissing(array $matches, \DateTimeImmutable $mutedAt): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $insert = BulkInsert::into(
            \sprintf(
                'INSERT %s INTO muted_entry (user_id, entry_id, rule_id, muted_at)',
                DatabasePlatform::insertIgnoreClause($connection),
            ),
            self::INSERT_CHUNK_SIZE,
        );
        $stamp = $mutedAt->format('Y-m-d H:i:s');

        return $insert->rows($connection, array_map(
            static fn (RuleMatchModel $match): array => [
                $match->rule->userId,
                $match->entryId,
                $match->rule->id,
                $stamp,
            ],
            $matches,
        ));
    }

    /** @param list<int> $entryIds */
    public function deleteForEntries(array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }

        $this->getEntityManager()->createQuery(
            sprintf('DELETE FROM %s mutedEntry WHERE IDENTITY(mutedEntry.entry) IN (:entryIds)', MutedEntry::class),
        )
            ->setParameter('entryIds', $entryIds)
            ->execute();
    }

    /** @param list<int> $feedIds */
    public function deleteForUserInFeeds(int $userId, array $feedIds): void
    {
        if ($feedIds === []) {
            return;
        }

        $this->getEntityManager()->createQuery(sprintf(
            'DELETE FROM %s mutedEntry WHERE IDENTITY(mutedEntry.user) = :user AND mutedEntry.entry IN'
            . ' (SELECT entry.id FROM %s entry WHERE entry.feed IN (:feedIds))',
            MutedEntry::class,
            Entry::class,
        ))
            ->setParameter('user', $userId)
            ->setParameter('feedIds', $feedIds)
            ->execute();
    }

    /**
     * A row stored between the read and the delete goes unreported; a removal locks the rule against that.
     *
     * @return list<int> the entries it brought back
     */
    public function deleteForRule(int $ruleId): array
    {
        $entryIds = self::findEntryIds($this->createRuleRowsQuery($ruleId));
        $this->getEntityManager()->createQuery(
            sprintf('DELETE FROM %s mutedEntry WHERE IDENTITY(mutedEntry.rule) = :rule', MutedEntry::class),
        )
            ->setParameter('rule', $ruleId)
            ->execute();

        return $entryIds;
    }

    /**
     * @param non-empty-list<int> $feedIds the feeds the rule keeps
     *
     * @return list<int> the entries it brought back
     */
    public function deleteForRuleOutsideFeeds(int $ruleId, array $feedIds): array
    {
        $entryIds = self::findEntryIds(
            $this->createRuleRowsQuery($ruleId)
                ->andWhere(sprintf(
                    'NOT EXISTS (SELECT 1 FROM %s entry WHERE entry = mutedEntry.entry AND entry.feed IN (:feedIds))',
                    Entry::class,
                ))
                ->setParameter('feedIds', $feedIds),
        );
        $this->deleteForRuleAndEntries($ruleId, $entryIds);

        return $entryIds;
    }

    /**
     * @param list<int> $entryIds
     *
     * @return array<int, RuleConditionModel> keyed by entry id
     */
    public function findReasonsForUser(int $userId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        /** @var list<array{entryId: int|string, kind: RuleConditionKind, reasonTerm: string}> $rows */
        $rows = $this->createQueryBuilder('mutedEntry')
            ->select('IDENTITY(mutedEntry.entry) AS entryId', 'rule.kind AS kind', 'rule.term AS reasonTerm')
            ->join('mutedEntry.rule', 'rule')
            ->where('IDENTITY(mutedEntry.user) = :user')
            ->andWhere('IDENTITY(mutedEntry.entry) IN (:entryIds)')
            ->setParameter('user', $userId)
            ->setParameter('entryIds', $entryIds)
            ->getQuery()
            ->getResult();

        $reasons = [];
        foreach ($rows as $row) {
            $reasons[(int) $row['entryId']] = new RuleConditionModel($row['kind'], $row['reasonTerm']);
        }

        return $reasons;
    }

    public function hasMutedEntryOrItemCopy(int $userId, int $entryId, ?int $canonicalItemId): bool
    {
        if (null === $canonicalItemId) {
            return $this->hasMutedEntryAmong($userId, 'IDENTITY(mutedEntry.entry) = :target', $entryId);
        }

        return $this->hasMutedEntryAmong(
            $userId,
            \sprintf(
                'mutedEntry.entry IN (SELECT copy.id FROM %s copy WHERE copy.canonicalItem = :target)',
                Entry::class,
            ),
            $canonicalItemId,
        );
    }

    public function hasMutedWithLabel(int $userId, int $labelId): bool
    {
        return $this->hasMutedEntryAmong(
            $userId,
            \sprintf(
                'mutedEntry.entry IN (SELECT IDENTITY(labelled.entry) FROM %s labelled'
                . ' WHERE labelled.label = :target AND labelled.rule IS NULL)',
                EntryLabel::class,
            ),
            $labelId,
        );
    }

    /** @return array<int, int> rule id => the entries it hides in feeds the user follows, exempt ones left out */
    public function countHiddenByRuleForUser(int $userId): array
    {
        /** @var list<array{ruleId: int|string, hiddenCount: int|string}> $rows */
        $rows = $this->createQueryBuilder('mutedEntry')
            ->select('IDENTITY(mutedEntry.rule) AS ruleId', 'COUNT(DISTINCT e.id) AS hiddenCount')
            ->join('mutedEntry.entry', 'e')
            ->join(Subscription::class, 's', 'WITH', 's.feed = e.feed AND s.user = mutedEntry.user')
            ->where('IDENTITY(mutedEntry.user) = :user')
            ->andWhere(MutedEntryDql::buildMutedOnly('e'))
            ->andWhere(ThreadRootDql::buildRootOnly('e'))
            ->groupBy('mutedEntry.rule')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getScalarResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['ruleId']] = (int) $row['hiddenCount'];
        }

        return $counts;
    }

    private function createRuleRowsQuery(int $ruleId): QueryBuilder
    {
        return $this->createQueryBuilder('mutedEntry')
            ->select('IDENTITY(mutedEntry.entry) AS entryId')
            ->where('IDENTITY(mutedEntry.rule) = :rule')
            ->setParameter('rule', $ruleId)
            ->orderBy('entryId');
    }

    /** @return list<int> */
    private static function findEntryIds(QueryBuilder $ruleRows): array
    {
        /** @var list<int|string> $rows */
        $rows = $ruleRows->getQuery()->getSingleColumnResult();

        return array_map(intval(...), $rows);
    }

    /** @param list<int> $entryIds */
    private function deleteForRuleAndEntries(int $ruleId, array $entryIds): void
    {
        $delete = $this->getEntityManager()->createQuery(sprintf(
            'DELETE FROM %s mutedEntry WHERE IDENTITY(mutedEntry.rule) = :rule'
            . ' AND IDENTITY(mutedEntry.entry) IN (:entryIds)',
            MutedEntry::class,
        ))->setParameter('rule', $ruleId);
        foreach (array_chunk($entryIds, self::ID_CHUNK_SIZE) as $chunk) {
            $delete->setParameter('entryIds', $chunk)->execute();
        }
    }

    private function hasMutedEntryAmong(int $userId, string $entryCondition, int $target): bool
    {
        $rows = $this->createQueryBuilder('mutedEntry')
            ->select('IDENTITY(mutedEntry.entry) AS entryId')
            ->where('IDENTITY(mutedEntry.user) = :user')
            ->andWhere($entryCondition)
            ->setParameter('user', $userId)
            ->setParameter('target', $target)
            ->setMaxResults(1)
            ->getQuery()
            ->getScalarResult();

        return [] !== $rows;
    }
}
