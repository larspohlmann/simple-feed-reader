<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Summary;

use App\Entity\AiProviderSettings;
use App\Entity\ArticleSummary;
use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Entity\SummarySettings;
use App\Entity\SummaryTarget;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Enum\SummarySource;
use App\Service\Curation\Recommendation\Run\Model\CallProgressModel;
use App\Service\Curation\Summary\Exception\EmptySummaryException;
use App\Service\Curation\Summary\Exception\SummariesUnavailableException;
use App\Service\Curation\Summary\Exception\SummaryInProgressException;
use App\Service\Curation\Summary\Exception\SummarySourceTooShortException;
use App\Service\Curation\Summary\Model\SummaryRequestModel;
use App\Service\Curation\Summary\SummaryTextListener\SummaryTextListenerInterface;
use App\Service\Curation\Summary\SummaryWriter;
use App\Tests\DbTestCase;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\RecordingShutdownHooks;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\StubChatClient;
use Symfony\Component\Lock\LockFactory;

final class SummaryWriterTest extends DbTestCase
{
    use SeedsUsers;

    private const string CREATED_AT = '2031-05-15 10:00:00';

    private User $owner;
    private AiProviderSettings $connection;
    private Entry $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('summary-writer@example.test');
        $this->connection = RecommendationRunFixtures::fromContainer(self::getContainer())
            ->seedReadyAiSettingsFor($this->owner, 'qwen3-14b');
        $this->entry = $this->persistedEntry();
    }

    public function testWritesAndSavesTheSummary(): void
    {
        $this->chat()->queueContent("  One. Two.\n");

        $summary = $this->write(self::words(200));

        self::assertSame('One. Two.', $summary->getText());
        self::assertSame(SummarySource::Reader, $summary->getSource());
        self::assertSame($this->connection->getModel(), $summary->getModel());
        self::assertSame(1, $this->summaryRowCount());
        self::assertSame(['usable'], $this->logVerdicts());
    }

    public function testRegenerateReplacesTheSavedSummary(): void
    {
        $this->chat()->queueContent('First summary.');
        $this->chat()->queueContent('Second summary.');

        $this->write(self::words(200));
        $this->write(self::words(200));
        $this->entityManager->clear();

        self::assertSame(1, $this->summaryRowCount());
        self::assertSame(
            ['Second summary.'],
            $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT text FROM article_summary WHERE user_id = ?',
                [$this->owner->requireId()],
            ),
        );
        self::assertSame(['usable', 'usable'], $this->logVerdicts());
    }

    public function testALinkSummaryIsSavedWithoutASourceAndReplacedOnRegenerate(): void
    {
        $link = SharedLinks::of(
            $this->entityManager,
            new LinkCardContent('https://example.com/summarised-link', 'Title', null, null, 'example.com'),
        );
        $request = new SummaryRequestModel(
            $this->owner,
            SummaryTarget::forLink($link),
            'Title',
            self::words(200),
            null,
        );
        $this->chat()->queueContent('First link summary.');
        $this->chat()->queueContent('Second link summary.');

        $this->writer()->begin($request)($this->ignoringListener());
        $summary = $this->writer()->begin($request)($this->ignoringListener());

        self::assertSame('Second link summary.', $summary->getText());
        self::assertNull($summary->getSource());
        self::assertSame(1, $this->summaryRowCount());
    }

    public function testAReadersSummariesOfAnEntryAndOfTwoLinksAreKeptApart(): void
    {
        $this->chat()->queueContent('Entry summary.');
        $this->chat()->queueContent('First link summary.');
        $this->chat()->queueContent('Second link summary.');

        $this->write(self::words(200));
        $this->writeLink('https://example.com/kept-apart-first');
        $this->writeLink('https://example.com/kept-apart-second');
        $this->entityManager->clear();

        self::assertSame(3, $this->summaryRowCount());
    }

    public function testALeadingThinkingBlockIsLeftOutOfTheSummary(): void
    {
        $this->chat()->queueContent("<think>\nThe reader wants two sentences.\n</think>\n\n  One. Two.\n");

        self::assertSame('One. Two.', $this->write(self::words(200))->getText());
    }

    public function testAnAnswerThatIsOnlyThinkingSavesNothing(): void
    {
        $this->chat()->queueContent('<think>No summary after all.</think> ');

        $this->expectException(EmptySummaryException::class);

        $this->write(self::words(200));
    }

    public function testThinkingTagsInsideTheSummaryAreKept(): void
    {
        $this->chat()->queueContent('It explains the <think></think> tags. Two.');

        self::assertSame('It explains the <think></think> tags. Two.', $this->write(self::words(200))->getText());
    }

    public function testListenerSeesTheTextGrow(): void
    {
        $this->chat()->queueStreamedReply(
            new CallProgressModel('One.', 10),
            new CallProgressModel('One. Two.', 20),
            new CallProgressModel('One. Two.', 30, 'stop'),
        );
        $listener = new class () implements SummaryTextListenerInterface {
            /** @var list<string> */
            public array $texts = [];

            public function textGrew(string $textSoFar): void
            {
                $this->texts[] = $textSoFar;
            }
        };

        $this->writer()->begin($this->request(self::words(200)))($listener);

        self::assertSame(['One.', 'One. Two.'], $listener->texts);
    }

    public function testReaderLeavingDoesNotStopTheSave(): void
    {
        $this->chat()->queueStreamedReply(
            new CallProgressModel('One.', 10),
            new CallProgressModel('One. Two.', 20),
        );
        $listener = new class () implements SummaryTextListenerInterface {
            public int $calls = 0;

            public function textGrew(string $textSoFar): void
            {
                $this->calls++;

                throw new \RuntimeException('The reader left.');
            }
        };

        $summary = $this->writer()->begin($this->request(self::words(200)))($listener);

        self::assertSame('One. Two.', $summary->getText());
        self::assertSame(1, $listener->calls);
        self::assertSame(1, $this->summaryRowCount());
        self::assertSame(['usable'], $this->logVerdicts());
    }

    public function testEmptyAnswerSavesNothing(): void
    {
        $this->chat()->queueContent(" \n\t ");

        try {
            $this->write(self::words(200));
            self::fail('A blank answer must not be saved.');
        } catch (EmptySummaryException) {
            self::assertSame(0, $this->summaryRowCount());
            self::assertSame(['unusable'], $this->logVerdicts());
        }
    }

    public function testDisabledFeatureRefuses(): void
    {
        $settings = new SummarySettings($this->owner);
        $settings->update(null, false);
        $this->entityManager->persist($settings);
        $this->entityManager->flush();

        try {
            $this->write(self::words(200));
            self::fail('Summaries are off.');
        } catch (SummariesUnavailableException) {
            self::assertSame(0, $this->summaryRunCount());
            self::assertSame([], $this->chat()->calls());
        }
    }

    public function testShortSourceRefuses(): void
    {
        try {
            $this->write(self::words(199));
            self::fail('A 199-word text is too short to summarise.');
        } catch (SummarySourceTooShortException) {
            self::assertSame(0, $this->summaryRunCount());
            self::assertSame([], $this->chat()->calls());
        }
    }

    public function testHeldLockRefuses(): void
    {
        $lockFactory = self::getContainer()->get(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $lockFactory);
        $heldLock = $lockFactory->createLock(
            sprintf('summary-%d-entry-%d', $this->owner->requireId(), $this->entry->requireId()),
        );
        self::assertTrue($heldLock->acquire());

        try {
            $this->write(self::words(200));
            self::fail('A second generation of the same summary must be refused.');
        } catch (SummaryInProgressException) {
            self::assertSame(0, $this->summaryRunCount());
        } finally {
            $heldLock->release();
        }
    }

    public function testTheLockIsReleasedAfterAFailedWrite(): void
    {
        $this->chat()->queueContent(' ');
        $this->chat()->queueContent('Written after all.');

        try {
            $this->write(self::words(200));
        } catch (EmptySummaryException) {
        }

        self::assertSame('Written after all.', $this->write(self::words(200))->getText());
    }

    public function testBeginningHoldsTheLockBeforeAnyTextIsWritten(): void
    {
        $pendingWrite = $this->writer()->begin($this->request(self::words(200)));

        try {
            $this->writer()->begin($this->request(self::words(200)));
            self::fail('The first begin holds the lock until its write ends.');
        } catch (SummaryInProgressException) {
            $this->chat()->queueContent('Written by the first.');
            self::assertSame('Written by the first.', $pendingWrite($this->ignoringListener())->getText());
        }
    }

    public function testAKilledRequestsShutdownHookFreesTheLock(): void
    {
        $shutdownHooks = self::getContainer()->get(RecordingShutdownHooks::class);
        self::assertInstanceOf(RecordingShutdownHooks::class, $shutdownHooks);
        $shutdownHooks->hooks = [];
        $abandonedWrite = $this->writer()->begin($this->request(self::words(200)));

        $shutdownHooks->runHooks();

        $this->chat()->queueContent('Written after the kill.');
        self::assertSame('Written after the kill.', $this->write(self::words(200))->getText());
    }

    public function testRequiringAConnectionAnswersTheWritingOne(): void
    {
        self::assertSame($this->connection, $this->writer()->requireConnection($this->owner));
    }

    private function write(string $sourceText): ArticleSummary
    {
        return $this->writer()->begin($this->request($sourceText))($this->ignoringListener());
    }

    private function writeLink(string $url): void
    {
        $link = SharedLinks::of($this->entityManager, new LinkCardContent($url, 'Title', null, null, 'example.com'));
        $this->writer()->begin(
            new SummaryRequestModel($this->owner, SummaryTarget::forLink($link), 'Title', self::words(200), null),
        )($this->ignoringListener());
    }

    private function request(string $sourceText): SummaryRequestModel
    {
        return new SummaryRequestModel(
            $this->owner,
            SummaryTarget::forEntry($this->entry, SummarySource::Reader),
            'Title',
            $sourceText,
            FeedLanguage::English,
        );
    }

    private static function words(int $count): string
    {
        return implode(' ', array_fill(0, $count, 'word'));
    }

    private function persistedEntry(): Entry
    {
        $feed = new Feed('https://example.com/' . uniqid('feed-', true) . '.rss');
        $now = new \DateTimeImmutable(self::CREATED_AT);
        $entry = new Entry($feed, uniqid('guid-', true), null, 'Title', $now, $now);
        $this->entityManager->persist($feed);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    /** @return list<string> */
    private function logVerdicts(): array
    {
        /** @var list<string> $verdicts */
        $verdicts = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT log.verdict FROM recommendation_run_log log'
            . ' JOIN summary_run run ON run.id = log.summary_run_id WHERE run.user_id = ? ORDER BY log.id',
            [$this->owner->requireId()],
        );

        return $verdicts;
    }

    private function summaryRowCount(): int
    {
        return $this->rowCount('SELECT COUNT(*) FROM article_summary WHERE user_id = ?');
    }

    private function summaryRunCount(): int
    {
        return $this->rowCount('SELECT COUNT(*) FROM summary_run WHERE user_id = ?');
    }

    private function rowCount(string $query): int
    {
        $count = $this->entityManager->getConnection()->fetchOne($query, [$this->owner->requireId()]);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function writer(): SummaryWriter
    {
        $writer = self::getContainer()->get(SummaryWriter::class);
        self::assertInstanceOf(SummaryWriter::class, $writer);

        return $writer;
    }

    private function chat(): StubChatClient
    {
        /** @var StubChatClient $chat */
        $chat = self::getContainer()->get(StubChatClient::class);

        return $chat;
    }

    private function ignoringListener(): SummaryTextListenerInterface
    {
        return new class () implements SummaryTextListenerInterface {
            public function textGrew(string $textSoFar): void
            {
            }
        };
    }
}
