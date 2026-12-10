<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Entity\EntryLabel;
use App\Entity\Label;
use App\Enum\CanonicalItemKind;
use App\Enum\MutedTermKind;
use App\Enum\UserChangeKind;
use App\Service\Library\ListCache\MuteExemptionWrites;
use App\Tests\DbTestCase;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;

final class MuteExemptionWritesTest extends DbTestCase
{
    use MutesEntries;
    use ReadsListCacheServices;
    use SeedsUsers;

    public function testAnExemptionChangeOnAnUnmutedEntryRecordsNothing(): void
    {
        $user = $this->user('exemption-unmuted@example.com');
        $entry = $this->persistEntry($this->persistFeed(), 'unmuted');

        $this->exemptionWrites()->recordExemptionChange($user->requireId(), $entry);

        self::assertTrue($this->userChanges()->findSince($user->requireId(), 0)->isEmpty());
    }

    public function testAnExemptionChangeOnAMutedCopyRecordsReaderWide(): void
    {
        $user = $this->user('exemption-copy@example.com');
        $item = CanonicalItems::buildItem(CanonicalItemKind::Mastodon, 'mastodon:exemption-copy');
        $this->entityManager->persist($item);
        $entry = $this->persistEntry($this->persistFeed('https://exemption.example/a.xml'), 'liked');
        $copy = $this->persistEntry($this->persistFeed('https://exemption.example/b.xml'), 'copy');
        $entry->linkTo($item);
        $copy->linkTo($item);
        $this->entityManager->flush();
        $this->muteEntry($user, $copy, $this->persistMutedTerm($user, MutedTermKind::Words, 'copy'));

        $this->exemptionWrites()->recordExemptionChange($user->requireId(), $entry);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testRemovingALabelThatExemptsAMutedEntryRecordsReaderWide(): void
    {
        $user = $this->user('exemption-label@example.com');
        $entry = $this->persistEntry($this->persistFeed(), 'labelled');
        $label = new Label($user, 'later');
        $this->entityManager->persist($label);
        $this->entityManager->persist(new EntryLabel($label, $entry));
        $this->entityManager->flush();
        $this->muteEntry($user, $entry, $this->persistMutedTerm($user, MutedTermKind::Words, 'labelled'));

        $this->exemptionWrites()->recordLabelRemoval($user->requireId(), $label->requireId(), $this->removal($label));

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testTheLabelRemovalRunsBeforeTheChangeIsRecorded(): void
    {
        $user = $this->user('exemption-label-order@example.com');
        $entry = $this->persistEntry($this->persistFeed(), 'ordered');
        $label = new Label($user, 'later');
        $this->entityManager->persist($label);
        $this->entityManager->persist(new EntryLabel($label, $entry));
        $this->entityManager->flush();
        $this->muteEntry($user, $entry, $this->persistMutedTerm($user, MutedTermKind::Words, 'ordered'));
        $recordedBeforeRemoval = null;

        $this->exemptionWrites()->recordLabelRemoval(
            $user->requireId(),
            $label->requireId(),
            function () use ($user, $label, &$recordedBeforeRemoval): void {
                $recordedBeforeRemoval = $this->collectRecordedKinds($user->requireId());
                $this->removal($label)();
            },
        );

        self::assertSame([], $recordedBeforeRemoval);
        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testRemovingALabelOnUnmutedEntriesRecordsNothing(): void
    {
        $user = $this->user('exemption-label-unmuted@example.com');
        $label = new Label($user, 'later');
        $this->entityManager->persist($label);
        $this->entityManager->persist(new EntryLabel($label, $this->persistEntry($this->persistFeed(), 'plain')));
        $this->entityManager->flush();

        $this->exemptionWrites()->recordLabelRemoval($user->requireId(), $label->requireId(), $this->removal($label));

        self::assertTrue($this->userChanges()->findSince($user->requireId(), 0)->isEmpty());
    }

    private function removal(Label $label): \Closure
    {
        return function () use ($label): void {
            $this->entityManager->remove($label);
            $this->entityManager->flush();
        };
    }

    private function exemptionWrites(): MuteExemptionWrites
    {
        $exemptionWrites = self::getContainer()->get(MuteExemptionWrites::class);
        self::assertInstanceOf(MuteExemptionWrites::class, $exemptionWrites);

        return $exemptionWrites;
    }
}
