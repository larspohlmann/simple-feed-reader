<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\Label;
use App\Entity\User;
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
        $entityManager = $this->labelEntityManager();
        $entryLabel = new EntryLabel($label, $entry, $labeledAt);
        $entityManager->persist($entryLabel);
        $entityManager->flush();

        return $entryLabel;
    }

    private function labelEntityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
