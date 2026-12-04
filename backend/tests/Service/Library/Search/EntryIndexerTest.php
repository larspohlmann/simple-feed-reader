<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Service\Library\Search\EntryIndexer;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Index\Model\IndexedEntryModel;
use App\Service\Library\Search\TranscriptText\TranscriptTextInterface;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryIndexers;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\NullLogger;

/**
 * Persists entries through the real EntityManager, because the one thing worth pinning is that each document carries
 * the id Doctrine assigned.
 */
final class EntryIndexerTest extends DbTestCase
{
    private function feed(string $title = 'Example Feed'): Feed
    {
        $feed = new Feed('https://example.com/feed-' . uniqid('', true));
        $feed->setTitle($title);
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed;
    }

    private function entry(Feed $feed, string $guid = 'g1'): Entry
    {
        $entry = new Entry(
            $feed,
            $guid,
            'https://example.com/' . $guid,
            'A Title',
            new \DateTimeImmutable('2026-08-01T00:00:00Z'),
            new \DateTimeImmutable('2026-08-01T00:00:00Z'),
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    public function testIndexingSendsTheThreadRootOnly(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $feed = $this->feed();
        $root = $this->entry($feed, 'g1');
        $continuation = $this->entry($feed, 'g2');
        $continuation->setParent($root);
        $this->entityManager->flush();

        EntryIndexers::with($writer)->index([$root, $continuation]);

        self::assertSame(
            [$root->requireId()],
            array_map(static fn (IndexedEntryModel $document): int => $document->id, $writer->upserted()),
        );
    }

    public function testIndexingOnlyContinuationsCallsNoEngine(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $feed = $this->feed();
        $continuation = $this->entry($feed, 'g2');
        $continuation->setParent($this->entry($feed, 'g1'));
        $this->entityManager->flush();

        EntryIndexers::with($writer)->index([$continuation]);

        self::assertSame([], $writer->calls);
    }

    public function testIndexingConfiguresTheWriterBeforeUpserting(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $indexer = EntryIndexers::with($writer);

        $indexer->index([$this->entry($this->feed())]);

        self::assertSame(['configure', 'upsert'], $writer->calls);
    }

    /** FeedOutcomePersister calls index() once per feed, up to 50 per sweep: the settings PATCH must go out once. */
    public function testConfigureIsSentOnlyOnceAcrossTwoIndexCalls(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $indexer = EntryIndexers::with($writer);
        $feed = $this->feed();

        $indexer->index([$this->entry($feed, 'g1')]);
        $indexer->index([$this->entry($feed, 'g2')]);

        self::assertSame(['configure', 'upsert', 'upsert'], $writer->calls);
    }

    /** A failed configure() is not remembered: the next index() retries, so an engine back from an outage recovers. */
    public function testAFailedConfigureIsRetriedOnTheNextIndexCall(): void
    {
        $writer = new RecordingSearchIndexWriter(new SearchEngineUnavailableException('down'));
        $logSpy = new TestHandler();
        $indexer = EntryIndexers::with($writer, new Logger('test', [$logSpy]));
        $feed = $this->feed();

        $indexer->index([$this->entry($feed, 'g1')]);
        $indexer->index([$this->entry($feed, 'g2')]);

        // Each call's configure() throws before upsert() ever runs, and each
        // failure is logged separately — proof the second call actually
        // retried rather than treating the first failure as done.
        self::assertSame(['configure', 'configure'], $writer->calls);
        self::assertCount(2, $logSpy->getRecords());
    }

    public function testTranscriptTextsAreLookedUpOnceForExactlyTheBatchIdsAndAttached(): void
    {
        $texts = new class implements TranscriptTextInterface {
            /** @var list<list<int>> */
            public array $lookups = [];

            public function findSearchTexts(array $entryIds): array
            {
                $this->lookups[] = $entryIds;

                return [$entryIds[1] => 'what was said'];
            }
        };
        $writer = new RecordingSearchIndexWriter();
        $indexer = new EntryIndexer($writer, $texts, new NullLogger());
        $feed = $this->feed();
        $first = $this->entry($feed, 'g1');
        $second = $this->entry($feed, 'g2');

        $indexer->index([$first, $second]);

        self::assertSame([[$first->requireId(), $second->requireId()]], $texts->lookups);
        self::assertNull($writer->upserts[0][0]->transcript);
        self::assertSame('what was said', $writer->upserts[0][1]->transcript);
    }

    public function testTheMappedDocumentCarriesThePlainTextContentAndTheFeedTitle(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $indexer = EntryIndexers::with($writer);

        $feed = $this->feed('The Daily Example');
        $entry = $this->entry($feed);
        $entry->recordText($entry->getText()->withSummary('A plain summary'));
        $entry->recordText($entry->getText()->withContentHtml('<p>Body <strong>text</strong> &amp; more.</p>'));
        $this->entityManager->flush();

        $indexer->index([$entry]);

        self::assertCount(1, $writer->upserts);
        $document = $writer->upserts[0][0];
        self::assertSame($entry->getId(), $document->id);
        self::assertSame($feed->requireId(), $document->feedId);
        self::assertSame('A Title', $document->title);
        self::assertSame('A plain summary', $document->summary);
        // Reduced to plain text, exactly as PlainText::fromHtmlBlocks() would:
        // tags stripped, entities decoded — never the raw HTML.
        self::assertSame('Body text & more.', $document->content);
        self::assertSame('The Daily Example', $document->feedTitle);
        self::assertSame($entry->getEffectiveDate(), $document->effectiveDate);
    }

    /**
     * PlainText::from() would fuse "cloud</p><p>Computing" into one token; fromHtmlBlocks() keeps the words at a
     * paragraph boundary apart.
     */
    public function testContentAtAParagraphBoundaryStaysTwoSeparateWords(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $indexer = EntryIndexers::with($writer);

        $entry = $this->entry($this->feed());
        $entry->recordText(
            $entry->getText()->withContentHtml('<p>Deployed to the cloud</p><p>Computing costs fell</p>'),
        );
        $this->entityManager->flush();

        $indexer->index([$entry]);

        self::assertSame(
            'Deployed to the cloud Computing costs fell',
            $writer->upserts[0][0]->content,
        );
    }

    public function testAnEntryWithNoBodyIndexesWithNullContent(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $indexer = EntryIndexers::with($writer);

        $indexer->index([$this->entry($this->feed())]);

        self::assertNull($writer->upserts[0][0]->content);
    }

    public function testAFilledTranscriptRidesAlongAndAnEntryWithoutOneCarriesNull(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $feed = $this->feed();
        $withTranscript = $this->entry($feed, 'g1');
        $without = $this->entry($feed, 'g2');
        $transcripts = new class ([$withTranscript->requireId() => 'Ann: Hallo']) implements TranscriptTextInterface {
            /** @param array<int, string> $texts */
            public function __construct(private readonly array $texts)
            {
            }

            public function findSearchTexts(array $entryIds): array
            {
                return $this->texts;
            }
        };
        $indexer = new EntryIndexer($writer, $transcripts, new NullLogger());

        $indexer->index([$withTranscript, $without]);

        self::assertSame('Ann: Hallo', $writer->upserts[0][0]->transcript);
        self::assertNull($writer->upserts[0][1]->transcript);
    }

    public function testAnEngineFailureIsLoggedAndSwallowedRatherThanThrown(): void
    {
        $failure = new SearchEngineUnavailableException('down');
        $writer = new RecordingSearchIndexWriter($failure);
        $logSpy = new TestHandler();
        $indexer = EntryIndexers::with($writer, new Logger('test', [$logSpy]));

        // No SearchEngineUnavailableException reaches this test — that is the
        // whole point: indexing must never be able to fail whatever called it.
        $indexer->index([$this->entry($this->feed())]);

        self::assertTrue($logSpy->hasErrorRecords());
        $records = $logSpy->getRecords();
        self::assertCount(1, $records);
        self::assertSame($failure, $records[0]->context['exception']);
    }

    public function testAnEmptyListDoesNothingAtAll(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $indexer = EntryIndexers::with($writer);

        $indexer->index([]);

        self::assertSame([], $writer->calls);
    }

    public function testForgetPassesTheIdsThroughUnchanged(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $indexer = EntryIndexers::with($writer);

        $indexer->forget([11, 12, 13]);

        self::assertSame([[11, 12, 13]], $writer->forgets);
    }

    public function testForgetSendsAtMostFiveHundredIdsPerRequest(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $indexer = EntryIndexers::with($writer);

        $indexer->forget(range(1, 1001));

        self::assertSame([500, 500, 1], array_map(\count(...), $writer->forgets));
        self::assertSame(range(1, 1001), array_merge(...$writer->forgets));
    }

    public function testForgetSwallowsAnEngineFailureTheSameWayIndexDoes(): void
    {
        $failure = new SearchEngineUnavailableException('down');
        $writer = new RecordingSearchIndexWriter($failure);
        $logSpy = new TestHandler();
        $indexer = EntryIndexers::with($writer, new Logger('test', [$logSpy]));

        $indexer->forget([11]);

        self::assertTrue($logSpy->hasErrorRecords());
        $records = $logSpy->getRecords();
        self::assertCount(1, $records);
        self::assertSame($failure, $records[0]->context['exception']);
    }

    public function testForgetWithAnEmptyListDoesNothingAtAll(): void
    {
        $writer = new RecordingSearchIndexWriter();
        $indexer = EntryIndexers::with($writer);

        $indexer->forget([]);

        self::assertSame([], $writer->calls);
    }
}
