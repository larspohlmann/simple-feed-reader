<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Entry;
use App\Entity\EntryTraits;
use App\Entity\User;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\ReloadsEntities;
use App\Tests\Support\StoredUserSettings;

final class EntryTraitsPersistenceTest extends DbTestCase
{
    use MutesEntries;
    use ReloadsEntities;

    public function testAnEntrysTraitsSurviveAReloadAndAChange(): void
    {
        $entry = $this->persistEntry($this->persistFeed(), 'Post');
        self::assertSame(0, $this->reload($entry)->getLocation()->getTraits()->toBits());

        $this->reload($entry)->getLocation()->recordTraits(new EntryTraits(6));
        $this->entityManager->flush();
        self::assertSame(6, $this->reload($entry)->getLocation()->getTraits()->toBits());

        $this->reload($entry)->getLocation()->recordTraits(new EntryTraits());
        $this->entityManager->flush();
        self::assertSame(0, $this->reload($entry)->getLocation()->getTraits()->toBits());
    }

    public function testAReadersHiddenTraitsSurviveAReloadAndAChange(): void
    {
        $reader = new User('hidden-traits@example.com', new \DateTimeImmutable('2026-12-01T00:00:00Z'));
        $this->entityManager->persist($reader);
        $this->entityManager->flush();
        self::assertSame(0, $this->reloadHiddenTraits($reader)->toBits());

        StoredUserSettings::reading($this->entityManager, $this->reload($reader))
            ->setHiddenTraits(new EntryTraits(6));
        $this->entityManager->flush();
        self::assertSame(6, $this->reloadHiddenTraits($reader)->toBits());
    }

    public function testRecordingTheStoredSetAgainChangesNothing(): void
    {
        $entry = $this->persistEntry($this->persistFeed(), 'Post');
        $entry->getLocation()->recordTraits(new EntryTraits(6));
        $reader = new User('same-traits@example.com', new \DateTimeImmutable('2026-12-01T00:00:00Z'));
        $this->entityManager->persist($reader);
        $this->entityManager->flush();
        StoredUserSettings::reading($this->entityManager, $reader)->setHiddenTraits(new EntryTraits(6));
        $this->entityManager->flush();

        $settings = StoredUserSettings::reading($this->entityManager, $this->reload($reader));
        $reloadedEntry = $this->entityManager->find(Entry::class, $entry->requireId());
        self::assertInstanceOf(Entry::class, $reloadedEntry);
        $reloadedEntry->getLocation()->recordTraits(new EntryTraits(6));
        $settings->setHiddenTraits(new EntryTraits(6));
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSets();

        self::assertSame([], $unitOfWork->getEntityChangeSet($reloadedEntry));
        self::assertSame([], $unitOfWork->getEntityChangeSet($settings));
    }

    private function reloadHiddenTraits(User $reader): EntryTraits
    {
        return StoredUserSettings::reading($this->entityManager, $this->reload($reader))->getHiddenTraits();
    }
}
