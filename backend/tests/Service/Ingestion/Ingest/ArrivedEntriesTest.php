<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Ingest;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\MutedEntry;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Repository\EntryStateRepository;
use App\Service\Ingestion\Ingest\ArrivedEntries;
use App\Service\Library\Search\Index\Model\IndexedEntryModel;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\LemmyPostCopies;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\SeedsUsers;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\MockClock;

final class ArrivedEntriesTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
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
        $this->persistRule($this->reader, RuleConditionKind::Words, '(g+)');
        $muted = $this->persistEntry($this->copies->all->getFeed(), '(g+) Neues');

        $settled = $this->arrived->settle([$this->copies->allCopy, $muted]);

        self::assertSame(2, $settled);
        self::assertSame(
            [$this->copies->allCopy->requireId(), $muted->requireId()],
            array_map(static fn (IndexedEntryModel $indexed): int => $indexed->id, $this->indexWriter->upserted()),
        );
        self::assertTrue($this->isReadByReader($this->copies->allCopy));
        self::assertSame([$muted->requireId()], $this->findMutedEntryIds());
    }

    public function testAnEntryIsMutedBeforeTheIndexSeesIt(): void
    {
        $this->persistRule($this->reader, RuleConditionKind::Words, '(g+)');
        $muted = $this->persistEntry($this->copies->all->getFeed(), '(g+) Neues');
        $connection = $this->entityManager->getConnection();
        $indexWriter = new class ($connection) implements SearchIndexWriterInterface {
            public ?int $mutedRowsAtUpsert = null;

            public function __construct(private readonly Connection $connection)
            {
            }

            public function configure(): void
            {
            }

            public function upsert(array $entries): void
            {
                $mutedEntryIds = $this->connection->fetchFirstColumn('SELECT entry_id FROM muted_entry');
                $this->mutedRowsAtUpsert = \count($mutedEntryIds);
            }

            public function forget(array $entryIds): void
            {
            }

            public function clear(): void
            {
            }

            public function awaitQueuedWrites(): void
            {
            }

            public function compact(): void
            {
            }
        };
        $clock = new MockClock('2026-11-29 12:00:00');

        ArrivedEntriesWiring::build($this->entityManager, $clock, $indexWriter)->settle([$muted]);

        self::assertSame(1, $indexWriter->mutedRowsAtUpsert);
    }

    public function testSettleCountsMutedEntriesAsNotUnread(): void
    {
        $this->persistRule($this->reader, RuleConditionKind::Words, '(g+)');

        $feed = $this->copies->all->getFeed();

        self::assertSame(
            1,
            $this->arrived->settle([$this->persistEntry($feed, '(g+) x'), $this->persistEntry($feed, 'Other')]),
        );
    }

    public function testALabelledPostCountsAsUnread(): void
    {
        $label = $this->labelNamed($this->reader, 'Work');
        $rule = $this->persistLabelingRule($label, 'neues');
        $labelled = $this->persistEntry($this->copies->all->getFeed(), 'Neues');

        self::assertSame(0, $this->arrived->settle([$labelled]));
        self::assertSame([[$labelled->requireId(), $rule->requireId()]], $this->findLabelRows($label));
    }

    public function testAPostHiddenByTwoRulesCountsOnceAsNotUnread(): void
    {
        $this->persistRule($this->reader, RuleConditionKind::Words, '(g+)');
        $this->persistRule($this->reader, RuleConditionKind::Words, 'tablet');
        $hidden = $this->persistEntry($this->copies->all->getFeed(), '(g+) tablet');

        self::assertSame(1, $this->arrived->settle([$hidden]));
        self::assertSame([$hidden->requireId()], $this->findMutedEntryIds());
    }

    public function testAMutedCopyStillInheritsTheReadAndCountsOnce(): void
    {
        $this->persistRule($this->reader, RuleConditionKind::Words, 'post title');

        self::assertSame(1, $this->arrived->settle([$this->copies->allCopy]));
        self::assertTrue($this->isReadByReader($this->copies->allCopy));
        self::assertSame([$this->copies->allCopy->requireId()], $this->findMutedEntryIds());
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
