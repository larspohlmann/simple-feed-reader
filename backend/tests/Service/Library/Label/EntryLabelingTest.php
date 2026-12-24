<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Label;

use App\Entity\Entry;
use App\Entity\EntryMarks;
use App\Entity\EntryState;
use App\Entity\Label;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Enum\UserChangeKind;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Service\Library\Label\EntryLabeling;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\SeedsUsers;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

final class EntryLabelingTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use ReadsListCacheServices;
    use SeedsUsers;

    public function testAttachingALabelToAMutedEntryRecordsReaderWide(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-attach-muted@example.com');
        $this->muteEntry($user, $entry, $this->persistMutedTerm($user, MutedTermKind::Words, 'entry'));

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testAttachingALabelToAnUnmutedEntryRecordsNothing(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-attach-unmuted@example.com');

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame([], $this->collectRecordedKinds($user->requireId()));
    }

    public function testDetachingALabelFromAMutedEntryRecordsReaderWide(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-detach-muted@example.com');
        $this->labeling()->attach($label, $this->findRow($user, $entry));
        $this->muteEntry($user, $entry, $this->persistMutedTerm($user, MutedTermKind::Words, 'entry'));

        $this->labeling()->detach($label, $entry);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testAnotherReadersMuteRecordsNothingForTheLabelOwner(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-other-mute@example.com');
        $other = $this->user('labeling-other-muter@example.com');
        $this->muteEntry($other, $entry, $this->persistMutedTerm($other, MutedTermKind::Words, 'entry'));

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame([], $this->collectRecordedKinds($user->requireId()));
        self::assertSame([], $this->collectRecordedKinds($other->requireId()));
    }

    public function testAttachStampsTheClocksNow(): void
    {
        $this->stopClockAt('2026-12-24T10:30:00+01:00');
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-stamp@example.com');

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame('2026-12-24 09:30:00', $this->readLabeledAt($label, $entry));
    }

    public function testAttachingAgainKeepsTheFirstDate(): void
    {
        $clock = $this->stopClockAt('2026-12-24T10:30:00+01:00');
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-again@example.com');
        $this->labeling()->attach($label, $this->findRow($user, $entry));

        $clock->modify('+1 day');
        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame('2026-12-24 09:30:00', $this->readLabeledAt($label, $entry));
    }

    public function testLabellingAnArticleWithoutStateCreatesItsState(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-state@example.com');

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        $states = $this->entityManager->getRepository(EntryState::class)->findBy(['entry' => $entry]);
        self::assertCount(1, $states);
        self::assertSame($user, $states[0]->getUser());
        self::assertFalse($states[0]->isHidden());
        self::assertEquals(EntryMarks::none(), $states[0]->marks());
    }

    public function testLabelsAttachedByNameKeepTheirOwnDatesAndTheFirstOfARepeatedName(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-by-name@example.com');

        $this->labeling()->attachByName($user, [$entry->requireId() => [
            new NamedLabelModel('Later', new \DateTimeImmutable('2026-12-01T09:00:00+01:00')),
            new NamedLabelModel('later', new \DateTimeImmutable('2026-12-02T09:00:00Z')),
            new NamedLabelModel('2024', new \DateTimeImmutable('2026-12-03T09:00:00Z')),
        ]]);

        self::assertSame('2026-12-01 08:00:00', $this->readLabeledAt($label, $entry));
        self::assertSame('2026-12-03 09:00:00', $this->readLabeledAt($this->labelNamed($user, '2024'), $entry));
    }

    /** @return array{User, Label, Entry} */
    private function seedLabelAndEntry(string $email): array
    {
        $user = $this->user($email);
        $label = new Label($user, 'Later');
        $this->entityManager->persist($label);
        $this->entityManager->flush();

        $feed = $this->persistFeed();
        $this->subscribe($user, $feed);

        return [$user, $label, $this->persistEntry($feed, 'entry')];
    }

    private function findRow(User $user, Entry $entry): EntryListRow
    {
        $entryList = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $entryList);

        return $entryList->getRowForUser($user->requireId(), $entry->requireId());
    }

    private function stopClockAt(string $time): MockClock
    {
        $clock = new MockClock($time);
        self::getContainer()->set(ClockInterface::class, $clock);

        return $clock;
    }

    private function readLabeledAt(Label $label, Entry $entry): mixed
    {
        return $this->entityManager->getConnection()->fetchOne(
            'SELECT labeled_at FROM entry_label WHERE label_id = ? AND entry_id = ?',
            [$label->requireId(), $entry->requireId()],
        );
    }

    private function labeling(): EntryLabeling
    {
        $labeling = self::getContainer()->get(EntryLabeling::class);
        self::assertInstanceOf(EntryLabeling::class, $labeling);

        return $labeling;
    }
}
