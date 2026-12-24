<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\MutedEntry;
use App\Entity\MutedTerm;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\MutedTermKind;
use App\Repository\MutedEntryRepository;
use App\Service\Library\Mute\Model\MutedEntryRowModel;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Tests\DbTestCase;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\QueryRecorder;

final class MutedEntryRepositoryTest extends DbTestCase
{
    use MutesEntries;

    private const string AT = '2026-11-29 13:00:00';

    private User $user;

    private User $other;

    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('mute-entries@example.com', new \DateTimeImmutable(self::AT));
        $this->other = new User('mute-entries-other@example.com', new \DateTimeImmutable(self::AT));
        $this->feed = new Feed('https://mute-entries.example/feed.xml');
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->other);
        $this->entityManager->persist($this->feed);
        $this->entityManager->flush();
    }

    public function testInsertMissingSkipsARowAlreadyStored(): void
    {
        $entry = $this->entryNamed('a');
        $first = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'first');
        $second = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'second');
        $at = new \DateTimeImmutable(self::AT);

        $written = $this->mutedEntries()->insertMissing([$this->row($entry, $first)], $at);
        $writtenAgain = $this->mutedEntries()->insertMissing([$this->row($entry, $second)], $at);

        self::assertSame(1, $written);
        self::assertSame(0, $writtenAgain);
        self::assertSame(
            [$entry->requireId() => 'first'],
            array_map(
                static fn (MutedTermDefinitionModel $reason): string => $reason->term,
                $this->mutedEntries()->findReasonsForUser($this->user->requireId(), [$entry->requireId()]),
            ),
        );
    }

    public function testInsertMissingWritesAnEmptyListAsNothing(): void
    {
        self::assertSame(0, $this->mutedEntries()->insertMissing([], new \DateTimeImmutable(self::AT)));
    }

    public function testRowsDieWithTheirEntryAndTheirTerm(): void
    {
        $keptEntry = $this->entryNamed('kept');
        $goneEntry = $this->entryNamed('gone');
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'x');
        $otherTerm = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'y');
        $this->muteEntry($this->user, $keptEntry, $term);
        $this->muteEntry($this->user, $goneEntry, $otherTerm);
        $this->muteEntry($this->user, $this->entryNamed('third'), $term);

        $this->entityManager->remove($goneEntry);
        $this->entityManager->flush();
        $this->entityManager->clear();
        self::assertSame(2, $this->countRows());

        $term = $this->entityManager->find(MutedTerm::class, $term->requireId());
        self::assertInstanceOf(MutedTerm::class, $term);
        $this->entityManager->remove($term);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countRows());
    }

    public function testRowsDieWithTheirUser(): void
    {
        $term = $this->persistMutedTerm($this->other, MutedTermKind::Words, 'x');
        $this->muteEntry($this->other, $this->entryNamed('a'), $term);
        $otherId = $this->other->requireId();
        $this->entityManager->clear();

        $other = $this->entityManager->find(User::class, $otherId);
        self::assertInstanceOf(User::class, $other);
        $this->entityManager->remove($other);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countRows());
        self::assertSame([], $this->entityManager->getRepository(MutedTerm::class)->findBy(['user' => $otherId]));
    }

    public function testDeleteForEntriesRemovesEveryUsersRowOfThoseEntries(): void
    {
        $gone = $this->entryNamed('gone');
        $kept = $this->entryNamed('kept');
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'x');
        $otherTerm = $this->persistMutedTerm($this->other, MutedTermKind::Words, 'x');
        $this->muteEntry($this->user, $gone, $term);
        $this->muteEntry($this->other, $gone, $otherTerm);
        $this->muteEntry($this->user, $kept, $term);

        $this->mutedEntries()->deleteForEntries([$gone->requireId()]);
        $this->mutedEntries()->deleteForEntries([]);

        self::assertSame(1, $this->countRows());
        self::assertSame([$kept->requireId()], $this->mutedEntries()->findEntryIdsForTerm($term->requireId()));
    }

    public function testDeleteForUserInFeedsKeepsOtherReadersAndOtherFeeds(): void
    {
        $elsewhere = new Feed('https://mute-entries.example/elsewhere.xml');
        $this->entityManager->persist($elsewhere);
        $inFeed = $this->entryNamed('in the feed');
        $outside = new Entry(
            $elsewhere,
            'outside',
            null,
            'outside',
            new \DateTimeImmutable(self::AT),
            new \DateTimeImmutable(self::AT),
        );
        $this->entityManager->persist($outside);
        $this->entityManager->flush();
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'x');
        $otherTerm = $this->persistMutedTerm($this->other, MutedTermKind::Words, 'x');
        $this->muteEntry($this->user, $inFeed, $term);
        $this->muteEntry($this->user, $outside, $term);
        $this->muteEntry($this->other, $inFeed, $otherTerm);

        $this->mutedEntries()->deleteForUserInFeeds($this->user->requireId(), [$this->feed->requireId()]);
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();
        $this->mutedEntries()->deleteForUserInFeeds($this->user->requireId(), []);
        self::assertSame([], $recorder->queries());

        self::assertSame([$outside->requireId()], $this->mutedEntries()->findEntryIdsForTerm($term->requireId()));
        self::assertSame([$inFeed->requireId()], $this->mutedEntries()->findEntryIdsForTerm($otherTerm->requireId()));
    }

    public function testDeleteForTermOutsideFeedsKeepsTheFeedsAndTheOtherTerms(): void
    {
        $elsewhere = $this->persistFeed('https://mute-entries.example/elsewhere.xml');
        $inFeed = $this->entryNamed('in the feed');
        $outside = $this->persistEntry($elsewhere, 'outside');
        $outsideOfOtherTerm = $this->persistEntry($elsewhere, 'outside too');
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'x');
        $otherTerm = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'y');
        $this->muteEntry($this->user, $inFeed, $term);
        $this->muteEntry($this->user, $outside, $term);
        $this->muteEntry($this->user, $outsideOfOtherTerm, $otherTerm);
        $othersTerm = $this->persistMutedTerm($this->other, MutedTermKind::Words, 'x');
        $this->muteEntry($this->other, $outside, $othersTerm);

        $broughtBack = $this->mutedEntries()->deleteForTermOutsideFeeds(
            $term->requireId(),
            [$this->feed->requireId()],
        );

        self::assertSame([$outside->requireId()], $broughtBack);
        self::assertSame([$inFeed->requireId()], $this->mutedEntries()->findEntryIdsForTerm($term->requireId()));
        self::assertSame(
            [$outsideOfOtherTerm->requireId()],
            $this->mutedEntries()->findEntryIdsForTerm($otherTerm->requireId()),
        );
        self::assertSame([$outside->requireId()], $this->mutedEntries()->findEntryIdsForTerm($othersTerm->requireId()));
    }

    public function testDeleteForTermOutsideFeedsLeavesARowThatArrivesAfterItsRead(): void
    {
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'x');
        $read = $this->entryNamed('read');
        $this->muteEntry($this->user, $read, $term);
        $arriving = $this->entryNamed('arriving');
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->interruptBefore('DELETE FROM muted_entry', function () use ($arriving, $term): void {
            $this->mutedEntries()->insertMissing([$this->row($arriving, $term)], new \DateTimeImmutable(self::AT));
        });

        $broughtBack = $this->mutedEntries()->deleteForTermOutsideFeeds($term->requireId(), []);

        self::assertSame([$read->requireId()], $broughtBack);
        self::assertSame([$arriving->requireId()], $this->mutedEntries()->findEntryIdsForTerm($term->requireId()));
    }

    public function testDeleteForTermOutsideNoFeedAtAllDeletesEveryRowOfTheTerm(): void
    {
        $entry = $this->entryNamed('in the feed');
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'x');
        $this->muteEntry($this->user, $entry, $term);

        $broughtBack = $this->mutedEntries()->deleteForTermOutsideFeeds($term->requireId(), []);

        self::assertSame([$entry->requireId()], $broughtBack);
        self::assertSame([], $this->mutedEntries()->findEntryIdsForTerm($term->requireId()));
    }

    public function testFindEntryIdsForTermListsItsEntriesAscending(): void
    {
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'x');
        $older = $this->entryNamed('older');
        $newer = $this->entryNamed('newer');
        $this->muteEntry($this->user, $newer, $term);
        $this->muteEntry($this->user, $older, $term);

        self::assertSame(
            [$older->requireId(), $newer->requireId()],
            $this->mutedEntries()->findEntryIdsForTerm($term->requireId()),
        );
    }

    public function testFindReasonsForUserIgnoresAnotherUsersRows(): void
    {
        $entry = $this->entryNamed('a');
        $this->muteEntry($this->other, $entry, $this->persistMutedTerm($this->other, MutedTermKind::Words, 'theirs'));
        $this->muteEntry($this->user, $entry, $this->persistMutedTerm($this->user, MutedTermKind::Account, '@mine'));

        $reasons = $this->mutedEntries()->findReasonsForUser($this->user->requireId(), [$entry->requireId()]);

        self::assertEquals(
            [$entry->requireId() => new MutedTermDefinitionModel(MutedTermKind::Account, '@mine')],
            $reasons,
        );
        self::assertSame([], $this->mutedEntries()->findReasonsForUser($this->user->requireId(), []));
    }

    public function testAMutedEntryIsFound(): void
    {
        $entry = $this->entryNamed('muted');
        $this->muteEntry($this->user, $entry, $this->persistMutedTerm($this->user, MutedTermKind::Words, 'x'));
        $unmuted = $this->entryNamed('unmuted');

        self::assertTrue(
            $this->mutedEntries()->hasMutedEntryOrItemCopy($this->user->requireId(), $entry->requireId(), null),
        );
        self::assertFalse(
            $this->mutedEntries()->hasMutedEntryOrItemCopy($this->user->requireId(), $unmuted->requireId(), null),
        );
    }

    public function testAMutedCopyOfTheItemIsFound(): void
    {
        $item = CanonicalItems::buildItem(CanonicalItemKind::Mastodon, 'mastodon:muted-copy');
        $this->entityManager->persist($item);
        $entry = $this->entryNamed('liked');
        $copy = $this->entryNamed('copy');
        $entry->linkTo($item);
        $copy->linkTo($item);
        $this->entityManager->flush();
        $this->muteEntry($this->user, $copy, $this->persistMutedTerm($this->user, MutedTermKind::Words, 'x'));

        self::assertTrue($this->mutedEntries()->hasMutedEntryOrItemCopy(
            $this->user->requireId(),
            $entry->requireId(),
            $item->requireId(),
        ));
        self::assertFalse($this->mutedEntries()->hasMutedEntryOrItemCopy(
            $this->user->requireId(),
            $this->entryNamed('elsewhere')->requireId(),
            null,
        ));
    }

    public function testAnotherReadersMuteIsNotFound(): void
    {
        $item = CanonicalItems::buildItem(CanonicalItemKind::Mastodon, 'mastodon:their-mute');
        $this->entityManager->persist($item);
        $entry = $this->entryNamed('theirs');
        $entry->linkTo($item);
        $this->entityManager->flush();
        $this->muteEntry($this->other, $entry, $this->persistMutedTerm($this->other, MutedTermKind::Words, 'x'));

        self::assertFalse($this->mutedEntries()->hasMutedEntryOrItemCopy(
            $this->user->requireId(),
            $entry->requireId(),
            $item->requireId(),
        ));
        self::assertFalse(
            $this->mutedEntries()->hasMutedEntryOrItemCopy($this->user->requireId(), $entry->requireId(), null),
        );
    }

    public function testAMutedEntryCarryingTheLabelIsFound(): void
    {
        $label = $this->labelNamed('reading');
        $muted = $this->entryNamed('muted');
        $this->attachLabel($label, $this->entryNamed('plain'));
        $this->attachLabel($label, $muted);
        $this->muteEntry($this->user, $muted, $this->persistMutedTerm($this->user, MutedTermKind::Words, 'x'));

        self::assertTrue($this->mutedEntries()->hasMutedWithLabel($this->user->requireId(), $label->requireId()));
        self::assertFalse($this->mutedEntries()->hasMutedWithLabel($this->other->requireId(), $label->requireId()));
    }

    public function testALabelOnUnmutedEntriesFindsNothing(): void
    {
        $label = $this->labelNamed('reading');
        $this->attachLabel($label, $this->entryNamed('plain'));
        $this->muteEntry(
            $this->user,
            $this->entryNamed('muted elsewhere'),
            $this->persistMutedTerm($this->user, MutedTermKind::Words, 'x'),
        );

        self::assertFalse($this->mutedEntries()->hasMutedWithLabel($this->user->requireId(), $label->requireId()));
    }

    private function labelNamed(string $name): Label
    {
        $label = new Label($this->user, $name);
        $this->entityManager->persist($label);
        $this->entityManager->flush();

        return $label;
    }

    private function attachLabel(Label $label, Entry $entry): void
    {
        $this->entityManager->persist(new EntryLabel($label, $entry, new \DateTimeImmutable('2026-12-24T10:00:00Z')));
        $this->entityManager->flush();
    }

    private function row(Entry $entry, MutedTerm $term): MutedEntryRowModel
    {
        return new MutedEntryRowModel($this->user->requireId(), $entry->requireId(), $term->requireId());
    }

    private function entryNamed(string $guid): Entry
    {
        $entry = new Entry(
            $this->feed,
            $guid,
            null,
            $guid,
            new \DateTimeImmutable(self::AT),
            new \DateTimeImmutable(self::AT),
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function countRows(): int
    {
        return \count($this->entityManager->getRepository(MutedEntry::class)->findAll());
    }

    private function mutedEntries(): MutedEntryRepository
    {
        $repository = $this->entityManager->getRepository(MutedEntry::class);
        self::assertInstanceOf(MutedEntryRepository::class, $repository);

        return $repository;
    }
}
