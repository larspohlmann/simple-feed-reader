<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryLabelRemoval;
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
        return $this->storeEntryLabel(new EntryLabel($label, $entry, $labeledAt, $rule));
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

    /** @return list<array{int, ?int}> entry id and rule id of each row that carries the label */
    private function findLabelRows(Label $label): array
    {
        $entityManager = $this->labelEntityManager();
        $entityManager->clear();

        $rows = $entityManager->getRepository(EntryLabel::class)
            ->findBy(['label' => $label->requireId()], ['entry' => 'ASC']);
        foreach ($rows as $row) {
            self::assertSame(null === $row->getRule(), $row->isByHand());
        }

        return array_map(
            static fn (EntryLabel $row): array => [$row->getEntry()->requireId(), $row->getRule()?->requireId()],
            $rows,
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
