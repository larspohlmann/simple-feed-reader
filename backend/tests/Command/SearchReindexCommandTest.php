<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\SearchReindexCommand;
use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\SavedSearch;
use App\Entity\User;
use App\Message\RebuildSearchIndex;
use App\Repository\EntryRepository;
use App\Repository\SavedSearchRepository;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use App\Service\Library\Search\SearchEngineCapability;
use App\Service\Library\Search\SearchIndexRebuild;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\EntryIndexers;
use App\Tests\Support\StoredMark;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * No running Meilisearch: RecordingSearchIndexWriter stands in, so these pin the command's own orchestration
 * (configure then clear, id-keyset batches, the count, both non-zero exits).
 */
final class SearchReindexCommandTest extends DbTestCase
{
    private function feed(string $title): Feed
    {
        $feed = new Feed('https://example.com/feed-' . uniqid('', true));
        $feed->setTitle($title);
        $this->entityManager->persist($feed);

        return $feed;
    }

    private function entry(Feed $feed, string $guid): Entry
    {
        $entry = new Entry(
            $feed,
            $guid,
            'https://example.com/' . $guid,
            'Title ' . $guid,
            new \DateTimeImmutable('2026-08-01T00:00:00Z'),
            new \DateTimeImmutable('2026-08-01T00:00:00Z'),
        );
        $this->entityManager->persist($entry);

        return $entry;
    }

    private function persistEntries(int $count): void
    {
        $feed = $this->feed('Example Feed');
        for ($index = 0; $index < $count; ++$index) {
            $this->entry($feed, 'guid-' . $index);
        }
        $this->entityManager->flush();
    }

    private function tester(
        SearchIndexWriterInterface $writer,
        string $engineUrl = 'http://meilisearch.test',
        int $batchSize = 500,
    ): CommandTester {
        /** @var EntryRepository $entryRepository */
        $entryRepository = self::getContainer()->get(EntryRepository::class);
        $savedSearches = self::getContainer()->get(SavedSearchRepository::class);
        self::assertInstanceOf(SavedSearchRepository::class, $savedSearches);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        $command = new SearchReindexCommand(
            new SearchIndexRebuild(
                $writer,
                $entryRepository,
                $this->entityManager,
                $savedSearches,
                EntryIndexers::with($writer),
                $batchSize,
            ),
            new SearchEngineCapability($engineUrl, ''),
            $bus,
        );

        return new CommandTester($command);
    }

    private function rebuildQueue(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.search_rebuild');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    public function testInBackgroundQueuesARebuildAndTouchesNoIndex(): void
    {
        $this->persistEntries(1);
        $writer = new RecordingSearchIndexWriter();

        $tester = $this->tester($writer);
        $tester->execute(['--in-background' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        $queued = $this->rebuildQueue()->getSent();
        self::assertCount(1, $queued);
        self::assertInstanceOf(RebuildSearchIndex::class, $queued[0]->getMessage());
        self::assertSame([], $writer->calls);
        self::assertStringContainsString('The worker will rebuild the search index', $tester->getDisplay());
    }

    public function testInBackgroundQueuesNothingWithoutAnEngine(): void
    {
        $tester = $this->tester(new RecordingSearchIndexWriter(), engineUrl: '');
        $tester->execute(['--in-background' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([], $this->rebuildQueue()->getSent());
    }

    public function testPrintsTheRunningCountAfterEveryBatch(): void
    {
        $this->persistEntries(3);

        $tester = $this->tester(new RecordingSearchIndexWriter(), batchSize: 2);
        $tester->execute([]);

        self::assertStringContainsString("  2 indexed\n", $tester->getDisplay());
        self::assertStringContainsString("  3 indexed\n", $tester->getDisplay());
    }

    public function testResetsEveryMembershipMarkSoTheSweepRematchesAgainstTheRebuiltIndex(): void
    {
        $this->persistEntries(1);
        $user = new User('reindex@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $search = new SavedSearch($user, 'climate', false);
        $search->advanceMatchedUpTo(500);
        $this->entityManager->persist($user);
        $this->entityManager->persist($search);
        $this->entityManager->flush();

        $tester = $this->tester(new RecordingSearchIndexWriter());
        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('1 saved-search membership marks reset', $tester->getDisplay());
        self::assertSame(0, StoredMark::of($this->entityManager, $search));
    }

    public function testConfiguresAndClearsBeforeIndexing(): void
    {
        $this->persistEntries(1);
        $writer = new RecordingSearchIndexWriter();

        $tester = $this->tester($writer);
        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(['configure', 'clear', 'upsert', 'awaitQueuedWrites', 'compact'], $writer->calls);
    }

    public function testCompactsEvenWhenThereIsNothingToIndex(): void
    {
        $writer = new RecordingSearchIndexWriter();

        $tester = $this->tester($writer);
        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(['configure', 'clear', 'awaitQueuedWrites', 'compact'], $writer->calls);
    }

    public function testBatchesAcrossMoreThanOneRoundTrip(): void
    {
        $this->persistEntries(5);
        $writer = new RecordingSearchIndexWriter();

        // Batch size 2 over 5 entries forces three round-trips (2, 2, 1) —
        // small enough to prove batching without persisting a table's worth
        // of rows just to exercise it.
        $tester = $this->tester($writer, batchSize: 2);
        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(
            ['configure', 'clear', 'upsert', 'upsert', 'upsert', 'awaitQueuedWrites', 'compact'],
            $writer->calls,
        );
        self::assertSame([2, 2, 1], array_map(count(...), $writer->upserts));
    }

    public function testLeavesNoIndexedEntryInTheIdentityMap(): void
    {
        $this->persistEntries(5);
        $this->entityManager->clear();

        $this->tester(new RecordingSearchIndexWriter(), batchSize: 2)->execute([]);

        $this->assertNoneManaged(Entry::class);
    }

    public function testReportsTheIndexedCount(): void
    {
        $this->persistEntries(3);
        $writer = new RecordingSearchIndexWriter();

        $tester = $this->tester($writer);
        $tester->execute([]);

        self::assertStringContainsString('Reindexed 3 entries.', $tester->getDisplay());
    }

    public function testTheIndexedCountLeavesAContinuationOut(): void
    {
        $feed = $this->feed('Example Feed');
        $root = $this->entry($feed, 'root');
        $this->entry($feed, 'continuation')->setParent($root);
        $this->entityManager->flush();

        $tester = $this->tester(new RecordingSearchIndexWriter());
        $tester->execute([]);

        self::assertStringContainsString('Reindexed 1 entries.', $tester->getDisplay());
    }

    public function testNoEngineConfiguredExitsNonZeroWithAReadableMessageAndTouchesNothing(): void
    {
        $this->persistEntries(1);
        $writer = new RecordingSearchIndexWriter();

        $tester = $this->tester($writer, engineUrl: '');
        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('No search engine is configured', $tester->getDisplay());
        self::assertSame([], $writer->calls);
    }

    public function testAnUnreachableEngineExitsNonZeroRatherThanReportingSuccess(): void
    {
        $this->persistEntries(1);
        $writer = new RecordingSearchIndexWriter(new SearchEngineUnavailableException('down'));

        $tester = $this->tester($writer);
        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('did not answer', $tester->getDisplay());
        self::assertStringNotContainsString('Reindexed', $tester->getDisplay());
    }
}
