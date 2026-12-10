<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Label;

use App\Entity\Entry;
use App\Entity\Label;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Enum\UserChangeKind;
use App\Service\Library\Label\EntryLabeling;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;

final class EntryLabelingTest extends DbTestCase
{
    use MutesEntries;
    use ReadsListCacheServices;
    use SeedsUsers;

    public function testAttachingALabelToAMutedEntryRecordsReaderWide(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-attach-muted@example.com');
        $this->muteEntry($user, $entry, $this->persistMutedTerm($user, MutedTermKind::Words, 'entry'));

        $this->labeling()->attach($label, $entry);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testAttachingALabelToAnUnmutedEntryRecordsNothing(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-attach-unmuted@example.com');

        $this->labeling()->attach($label, $entry);

        self::assertSame([], $this->collectRecordedKinds($user->requireId()));
    }

    public function testDetachingALabelFromAMutedEntryRecordsReaderWide(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-detach-muted@example.com');
        $this->labeling()->attach($label, $entry);
        $this->muteEntry($user, $entry, $this->persistMutedTerm($user, MutedTermKind::Words, 'entry'));

        $this->labeling()->detach($label, $entry);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testAnotherReadersMuteRecordsNothingForTheLabelOwner(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-other-mute@example.com');
        $other = $this->user('labeling-other-muter@example.com');
        $this->muteEntry($other, $entry, $this->persistMutedTerm($other, MutedTermKind::Words, 'entry'));

        $this->labeling()->attach($label, $entry);

        self::assertSame([], $this->collectRecordedKinds($user->requireId()));
        self::assertSame([], $this->collectRecordedKinds($other->requireId()));
    }

    /** @return array{User, Label, Entry} */
    private function seedLabelAndEntry(string $email): array
    {
        $user = $this->user($email);
        $label = new Label($user, 'Later');
        $this->entityManager->persist($label);
        $this->entityManager->flush();

        return [$user, $label, $this->persistEntry($this->persistFeed(), 'entry')];
    }

    private function labeling(): EntryLabeling
    {
        $labeling = self::getContainer()->get(EntryLabeling::class);
        self::assertInstanceOf(EntryLabeling::class, $labeling);

        return $labeling;
    }
}
