<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Ingest;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\MutedEntry;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Repository\EntryStateRepository;
use App\Service\Ingestion\Ingest\ArrivedEntries;
use App\Service\Library\Search\Index\Model\IndexedEntryModel;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\LemmyPostCopies;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;
use Symfony\Component\Clock\MockClock;

final class ArrivedEntriesTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private RecordingSearchIndexWriter $indexWriter;
    private ArrivedEntries $arrived;
    private User $reader;
    private LemmyPostCopies $copies;

    protected function setUp(): void
    {
        parent::setUp();

        $this->indexWriter = new RecordingSearchIndexWriter();
        $this->arrived = ArrivedEntriesWiring::build(
            $this->entityManager,
            new MockClock('2026-11-29 12:00:00'),
            $this->indexWriter,
        );
        $this->reader = $this->user('reader@example.com');
        $this->copies = LemmyPostCopies::persistPair($this->entityManager, $this->reader);
        $state = new EntryState($this->reader, $this->copies->localCopy);
        $state->hide(new \DateTimeImmutable('2026-11-28 00:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }

    public function testSettleIndexesInheritsAndMutes(): void
    {
        $this->persistMutedTerm($this->reader, MutedTermKind::Words, '(g+)');
        $muted = $this->persistEntry('(g+) Neues');

        $settled = $this->arrived->settle([$this->copies->allCopy, $muted]);

        self::assertSame(2, $settled);
        self::assertSame(
            [$this->copies->allCopy->requireId(), $muted->requireId()],
            array_map(static fn (IndexedEntryModel $indexed): int => $indexed->id, $this->indexWriter->upserted()),
        );
        self::assertTrue($this->isReadByReader($this->copies->allCopy));
        self::assertSame([$muted->requireId()], $this->findMutedEntryIds());
    }

    public function testSettleCountsMutedEntriesAsNotUnread(): void
    {
        $this->persistMutedTerm($this->reader, MutedTermKind::Words, '(g+)');

        self::assertSame(1, $this->arrived->settle([$this->persistEntry('(g+) x'), $this->persistEntry('Other')]));
    }

    public function testAMutedCopyStillInheritsTheReadAndCountsOnce(): void
    {
        $this->persistMutedTerm($this->reader, MutedTermKind::Words, 'post title');

        self::assertSame(1, $this->arrived->settle([$this->copies->allCopy]));
        self::assertTrue($this->isReadByReader($this->copies->allCopy));
        self::assertSame([$this->copies->allCopy->requireId()], $this->findMutedEntryIds());
    }

    private function persistEntry(string $title): Entry
    {
        $published = new \DateTimeImmutable('2026-11-29 10:00:00');
        $entry = new Entry($this->copies->all->getFeed(), uniqid('guid-', true), null, $title, $published, $published);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function isReadByReader(Entry $entry): bool
    {
        $states = $this->entityManager->getRepository(EntryState::class);
        self::assertInstanceOf(EntryStateRepository::class, $states);
        $this->entityManager->clear();

        return true === $states->findOneForUserEntry($this->reader->requireId(), $entry->requireId())?->isHidden();
    }

    /** @return list<int> */
    private function findMutedEntryIds(): array
    {
        return array_map(
            static fn (MutedEntry $row): int => $row->getEntry()->requireId(),
            $this->entityManager->getRepository(MutedEntry::class)->findAll(),
        );
    }
}
