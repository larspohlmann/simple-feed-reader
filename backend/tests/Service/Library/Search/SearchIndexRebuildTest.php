<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\SavedSearch;
use App\Entity\User;
use App\Repository\EntryRepository;
use App\Repository\SavedSearchRepository;
use App\Service\Library\Search\SearchIndexRebuild;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryIndexers;
use App\Tests\Support\StoredMark;

final class SearchIndexRebuildTest extends DbTestCase
{
    private function rebuild(RecordingSearchIndexWriter $writer, int $batchSize = 500): SearchIndexRebuild
    {
        $entries = self::getContainer()->get(EntryRepository::class);
        self::assertInstanceOf(EntryRepository::class, $entries);
        $savedSearches = self::getContainer()->get(SavedSearchRepository::class);
        self::assertInstanceOf(SavedSearchRepository::class, $savedSearches);

        return new SearchIndexRebuild(
            $writer,
            $entries,
            $this->entityManager,
            $savedSearches,
            EntryIndexers::with($writer),
            $batchSize,
        );
    }

    private function persistEntries(int $count): void
    {
        $feed = new Feed('https://example.com/feed-' . uniqid('', true));
        $feed->setTitle('Example Feed');
        $this->entityManager->persist($feed);
        for ($index = 0; $index < $count; ++$index) {
            $this->entityManager->persist(new Entry(
                $feed,
                'guid-' . $index,
                'https://example.com/guid-' . $index,
                'Title ' . $index,
                new \DateTimeImmutable('2026-08-01T00:00:00Z'),
                new \DateTimeImmutable('2026-08-01T00:00:00Z'),
            ));
        }
        $this->entityManager->flush();
    }

    private function persistMarkedSearch(): SavedSearch
    {
        $user = new User('rebuild@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $search = new SavedSearch($user, 'climate', false);
        $search->advanceMatchedUpTo(500);
        $this->entityManager->persist($user);
        $this->entityManager->persist($search);
        $this->entityManager->flush();

        return $search;
    }

    public function testCompactsOnlyAfterTheQueuedWritesHaveSettled(): void
    {
        $this->persistEntries(1);
        $writer = new RecordingSearchIndexWriter();

        $this->rebuild($writer)->rebuild();

        self::assertSame(['configure', 'clear', 'upsert', 'awaitQueuedWrites', 'compact'], $writer->calls);
    }

    public function testResetsEveryMembershipMarkAndReportsTheCounts(): void
    {
        $this->persistEntries(3);
        $search = $this->persistMarkedSearch();

        $outcome = $this->rebuild(new RecordingSearchIndexWriter())->rebuild();

        self::assertSame(3, $outcome->indexedCount);
        self::assertSame(1, $outcome->resetMarkCount);
        self::assertSame(0, StoredMark::of($this->entityManager, $search));
    }

    public function testReportsTheRunningCountAfterEveryBatch(): void
    {
        $this->persistEntries(5);
        $progress = [];

        $this->rebuild(new RecordingSearchIndexWriter(), batchSize: 2)->rebuild(
            static function (int $indexed) use (&$progress): void {
                $progress[] = $indexed;
            },
        );

        self::assertSame([2, 4, 5], $progress);
    }
}
