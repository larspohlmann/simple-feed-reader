<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryLabelRemoval;
use App\Entity\EntryLabelRule;
use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Repository\LabelRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Labels of a user and the entries that carry them, stored and flushed. For a kernel test case. */
trait NamesLabels
{
    /** The user's label of that name, created when the user has none yet. */
    private function labelNamed(User $user, string $name): Label
    {
        $entityManager = $this->labelEntityManager();
        $labels = $entityManager->getRepository(Label::class);
        self::assertInstanceOf(LabelRepository::class, $labels);

        $label = $labels->findForUserByName($user->requireId(), $name);
        if (null !== $label) {
            return $label;
        }
        $label = new Label($user, $name);
        $entityManager->persist($label);
        $entityManager->flush();

        return $label;
    }

    private function attachLabel(
        Label $label,
        Entry $entry,
        \DateTimeImmutable $labeledAt = new \DateTimeImmutable('2026-12-24T10:00:00Z'),
    ): EntryLabel {
        return $this->storeEntryLabel(new EntryLabel($label, $entry, $labeledAt));
    }

    private function attachLabelByRule(
        Label $label,
        Entry $entry,
        Rule $rule,
        \DateTimeImmutable $labeledAt = new \DateTimeImmutable('2026-12-24T10:00:00Z'),
    ): EntryLabel {
        $entryLabel = $this->storeEntryLabel(new EntryLabel($label, $entry, $labeledAt, false));
        $this->storeMatchRow($rule, $entry);

        return $entryLabel;
    }

    /** For a post that carries the rule's label already. */
    private function storeMatchRow(Rule $rule, Entry $entry): void
    {
        $entityManager = $this->labelEntityManager();
        $entityManager->persist(new EntryLabelRule($rule, $entry));
        $entityManager->flush();
    }

    private function storeEntryLabel(EntryLabel $entryLabel): EntryLabel
    {
        $entityManager = $this->labelEntityManager();
        $entityManager->persist($entryLabel);
        $entityManager->flush();

        return $entryLabel;
    }

    private function persistLabelingRule(Label $label, string $term = 'labelled'): Rule
    {
        $entityManager = $this->labelEntityManager();
        $createdAt = new \DateTimeImmutable('2026-12-24T09:00:00Z');
        $rule = new Rule(
            $label->getUser(),
            RuleAction::Label,
            RuleConditionKind::Words,
            $term,
            $term,
            $createdAt,
            $label,
        );
        $entityManager->persist($rule);
        $entityManager->flush();

        return $rule;
    }

    private function markTakenOff(Label $label, Entry ...$entries): void
    {
        $entityManager = $this->labelEntityManager();
        foreach ($entries as $entry) {
            $entityManager->persist(new EntryLabelRemoval($label, $entry));
        }
        $entityManager->flush();
    }

    /**
     * Fails for a rule's label without a rule, and for a match without its label.
     *
     * @return list<array{int, ?int}> each entry that carries the label with null for one set by hand, else once with
     *     each rule that sets it
     */
    private function findLabelRows(Label $label): array
    {
        $matchRows = $this->findMatchRows($label);
        $rows = [];
        $labelledIds = [];
        foreach (
            $this->labelEntityManager()->getRepository(EntryLabel::class)
                ->findBy(['label' => $label->requireId()], ['entry' => 'ASC']) as $entryLabel
        ) {
            $entryId = $entryLabel->getEntry()->requireId();
            $labelledIds[] = $entryId;
            $rowsOfEntry = array_values(array_filter(
                $matchRows,
                static fn (array $matchRow): bool => $matchRow[0] === $entryId,
            ));
            self::assertTrue($entryLabel->isByHand() || [] !== $rowsOfEntry, 'No rule sets this label.');
            array_push($rows, ...($entryLabel->isByHand() ? [[$entryId, null]] : $rowsOfEntry));
        }
        self::assertSame([], array_diff(array_column($matchRows, 0), $labelledIds), 'A match lacks its label.');

        return $rows;
    }

    /** @return list<array{int, int}> entry id and rule id of each match stored for a rule with the label */
    private function findMatchRows(Label $label): array
    {
        $entityManager = $this->labelEntityManager();
        $entityManager->clear();
        /** @var list<EntryLabelRule> $matchRows */
        $matchRows = $entityManager->createQueryBuilder()
            ->select('matchRow')
            ->from(EntryLabelRule::class, 'matchRow')
            ->join('matchRow.rule', 'rule')
            ->where('rule.label = :label')
            ->setParameter('label', $label->requireId())
            ->orderBy('matchRow.entry')
            ->addOrderBy('matchRow.rule')
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (EntryLabelRule $matchRow): array
                => [$matchRow->getEntry()->requireId(), $matchRow->getRule()->requireId()],
            $matchRows,
        );
    }

    /** @return list<int> */
    private function findTakenOffEntryIds(Label $label): array
    {
        return array_map(
            static fn (EntryLabelRemoval $removal): int => $removal->getEntry()->requireId(),
            $this->labelEntityManager()->getRepository(EntryLabelRemoval::class)
                ->findBy(['label' => $label->requireId()], ['entry' => 'ASC']),
        );
    }

    private function readLabeledAt(Label $label, Entry $entry): mixed
    {
        return $this->labelEntityManager()->getConnection()->fetchOne(
            'SELECT labeled_at FROM entry_label WHERE label_id = ? AND entry_id = ?',
            [$label->requireId(), $entry->requireId()],
        );
    }

    private function labelEntityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
