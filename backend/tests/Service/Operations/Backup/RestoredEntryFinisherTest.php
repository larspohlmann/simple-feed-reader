<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\MutedEntry;
use App\Entity\Subscription;
use App\Enum\RuleConditionKind;
use App\Repository\EntryRepository;
use App\Service\Foundation\CanonicalItem\CanonicalItemLinker;
use App\Service\Ingestion\Ingest\ArrivedEntries;
use App\Service\Operations\Backup\RestoredEntryFinisher;
use App\Service\Operations\Backup\RestoreEntries\RestoreEntriesInterface;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;
use Doctrine\ORM\EntityManagerInterface;

final class RestoredEntryFinisherTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    public function testTheWalkStartsRightBeforeTheLowestCreatedEntry(): void
    {
        $walked = new \ArrayObject();

        $this->buildFinisher($this->buildRecordingEntries($walked))->finishCreated([9, 7, 12]);

        self::assertSame([6], $walked->getArrayCopy());
    }

    public function testNoCreatedEntryWalksNothing(): void
    {
        $walked = new \ArrayObject();

        $this->buildFinisher($this->buildRecordingEntries($walked))->finishCreated([]);

        self::assertSame([], $walked->getArrayCopy());
    }

    public function testRestoredEntriesAreMatchedAgainstTheRestoredRules(): void
    {
        $user = $this->user('restorer@example.com');
        $feed = new Feed('https://example.com/feed.xml');
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01')));
        $this->persistRule($user, RuleConditionKind::Words, '(g+)');
        $published = new \DateTimeImmutable('2026-11-29 10:00:00');
        $muted = new Entry($feed, 'muted', null, '(g+) Neues', $published, $published);
        $kept = new Entry($feed, 'kept', null, 'Neues', $published, $published);
        $this->entityManager->persist($muted);
        $this->entityManager->persist($kept);
        $this->entityManager->flush();
        $mutedId = $muted->requireId();
        $entries = $this->entityManager->getRepository(Entry::class);
        self::assertInstanceOf(EntryRepository::class, $entries);

        $this->buildFinisher($entries)->finishCreated([$mutedId, $kept->requireId()]);

        self::assertSame(
            [$mutedId],
            array_map(
                static fn (MutedEntry $row): int => $row->getEntry()->requireId(),
                $this->entityManager->getRepository(MutedEntry::class)->findAll(),
            ),
        );
    }

    /** @param \ArrayObject<int, int> $walked the id each walk started after, filled as the finisher asks */
    private function buildRecordingEntries(\ArrayObject $walked): RestoreEntriesInterface
    {
        return new class ($walked) implements RestoreEntriesInterface {
            /** @param \ArrayObject<int, int> $startedAfter */
            public function __construct(private \ArrayObject $startedAfter)
            {
            }

            public function entriesAfterId(int $lastId, int $limit): array
            {
                $this->startedAfter->append($lastId);

                return [];
            }

            public function findAllByIds(array $entryIds): array
            {
                return [];
            }

            public function guidHashToIdMapForFeed(int $feedId): array
            {
                return [];
            }

            public function entryIdsByGuidHash(int $feedId, array $guidHashes): array
            {
                return [];
            }
        };
    }

    private function buildFinisher(RestoreEntriesInterface $entries): RestoredEntryFinisher
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $linker = self::getContainer()->get(CanonicalItemLinker::class);
        $arrived = self::getContainer()->get(ArrivedEntries::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        self::assertInstanceOf(CanonicalItemLinker::class, $linker);
        self::assertInstanceOf(ArrivedEntries::class, $arrived);

        return new RestoredEntryFinisher($entityManager, $entries, $linker, $arrived);
    }
}
