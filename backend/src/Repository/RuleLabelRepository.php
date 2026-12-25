<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\Label;
use App\Service\Library\Rule\Model\RuleMatchModel;
use Doctrine\ORM\EntityManagerInterface;

final readonly class RuleLabelRepository
{
    private const int ID_CHUNK_SIZE = 500;

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Labels each matched entry in its rule's name, with the entry's own date. The statement itself reads the removals:
     * one stored after the matching still counts.
     *
     * @param list<RuleMatchModel> $matches for an entry, each user's lowest rule id first
     *
     * @return int the rows written
     */
    public function addForRules(array $matches): int
    {
        return RuleMatchInsert::into(
            'entry_label (label_id, entry_id, labeled_at, rule_id, by_hand)',
            'rule.label_id, entry.id, entry.effective_date, rule.id, 0',
            'NOT EXISTS (SELECT 1 FROM entry_label_removal removal'
            . ' WHERE removal.label_id = rule.label_id AND removal.entry_id = entry.id)',
        )->store($this->entityManager->getConnection(), $matches);
    }

    /** @param list<int> $entryIds */
    public function deleteForEntries(array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }

        $this->entityManager->createQuery(\sprintf(
            'DELETE FROM %s entryLabel WHERE entryLabel.entry IN (:entryIds) AND entryLabel.byHand = false',
            EntryLabel::class,
        ))
            ->setParameter('entryIds', $entryIds)
            ->execute();
    }

    /** @param list<int> $feedIds */
    public function deleteInFeeds(int $userId, array $feedIds): void
    {
        if ($feedIds === []) {
            return;
        }

        $this->entityManager->createQuery(\sprintf(
            'DELETE FROM %s entryLabel WHERE entryLabel.byHand = false'
            . ' AND entryLabel.label IN (SELECT label.id FROM %s label WHERE label.user = :user)'
            . ' AND entryLabel.entry IN (SELECT entry.id FROM %s entry WHERE entry.feed IN (:feedIds))',
            EntryLabel::class,
            Label::class,
            Entry::class,
        ))
            ->setParameter('user', $userId)
            ->setParameter('feedIds', $feedIds)
            ->execute();
    }

    /**
     * @param list<int> $keptFeedIds with none, all the rule's labels go
     *
     * @return list<int> the entries it took the label off
     */
    public function deleteForRule(int $ruleId, array $keptFeedIds): array
    {
        $entryIds = $this->findRuleEntryIds($ruleId, $keptFeedIds);
        $delete = $this->entityManager->createQuery(\sprintf(
            'DELETE FROM %s entryLabel WHERE entryLabel.rule = :rule AND entryLabel.entry IN (:entryIds)',
            EntryLabel::class,
        ))->setParameter('rule', $ruleId);
        foreach (array_chunk($entryIds, self::ID_CHUNK_SIZE) as $chunk) {
            $delete->setParameter('entryIds', $chunk)->execute();
        }

        return $entryIds;
    }

    /**
     * @param list<int> $exceptFeedIds
     *
     * @return list<int> lowest first
     */
    private function findRuleEntryIds(int $ruleId, array $exceptFeedIds): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(entryLabel.entry) AS entryId')
            ->from(EntryLabel::class, 'entryLabel')
            ->where('entryLabel.rule = :rule')
            ->setParameter('rule', $ruleId)
            ->orderBy('entryId');
        if ($exceptFeedIds !== []) {
            $query->join('entryLabel.entry', 'entry')
                ->andWhere('entry.feed NOT IN (:feedIds)')
                ->setParameter('feedIds', $exceptFeedIds);
        }
        /** @var list<int|string> $entryIds */
        $entryIds = $query->getQuery()->getSingleColumnResult();

        return array_map(intval(...), $entryIds);
    }
}
