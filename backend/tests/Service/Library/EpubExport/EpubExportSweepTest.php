<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport;

use App\Entity\Entry;
use App\Entity\EntryText;
use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use App\Entity\Feed;
use App\Entity\User;
use App\Enum\EpubExportStatus;
use App\Repository\DuplicateCollapseDql;
use App\Repository\EntryListRepository;
use App\Repository\EntryProjection;
use App\Repository\EntryScopePredicates;
use App\Repository\EpubExportArticleRepository;
use App\Repository\EpubExportRepository;
use App\Repository\EpubSelectionRepository;
use App\Repository\LinkCardRepository;
use App\Service\Content\ArticleSite\SiteIcon\PageSiteIcon;
use App\Service\Content\Reader\ArticleExtractor\ArticleExtractorInterface;
use App\Service\Content\Reader\EntryArticleReader;
use App\Service\Content\Reader\ExtractionCoverageGate;
use App\Service\Content\Reader\HeroImageSelector;
use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\OriginalHeroResolver;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Persistence\ManagerReopener;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\Sanitize\ServedHtmlSanitizer;
use App\Service\Library\EpubExport\EpubArticlePreparation;
use App\Service\Library\EpubExport\EpubBodyConverter;
use App\Service\Library\EpubExport\EpubChapterReader;
use App\Service\Library\EpubExport\EpubExportFiles;
use App\Service\Library\EpubExport\EpubExportName;
use App\Service\Library\EpubExport\EpubExportQueue;
use App\Service\Library\EpubExport\EpubExportStep;
use App\Service\Library\EpubExport\EpubExportSweep;
use App\Service\Library\EpubExport\EpubFeedTextComposer;
use App\Service\Library\EpubExport\EpubImageLoader;
use App\Service\Library\EpubExport\EpubWriter;
use App\Service\Library\EpubExport\Exception\UnreadableEpubChapterException;
use App\Service\Library\EpubExport\Factory\EpubBookFactory;
use App\Service\Library\EpubExport\Model\EpubChapterModel;
use App\Service\Library\EpubExport\Model\EpubExportSweepReportModel;
use App\Service\Outbound\Image\ImageFitter\GdImageFitter;
use App\Service\Outbound\Image\ImageProxy\ImageProxyInterface;
use App\Service\Outbound\Image\Model\ProxiedImageModel;
use App\Tests\DbTestCase;
use App\Tests\Support\LockLostAfterFirstRefreshStore;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\PngImageFactory;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\ThreadChains;
use App\Tests\Support\TtlRecordingLockFactory;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class EpubExportSweepTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private const string LOCK_NAME = 'epub-exports';
    private const string PAGE_ONE = 'https://example.com/one';
    private const string PAGE_TWO = 'https://example.com/two';
    private const string PAGE_THREE = 'https://example.com/three';
    private const string FIRST_IMAGE = 'https://example.com/first.png';
    private const string SECOND_IMAGE = 'https://example.com/second.png';

    /** 9999-12-31T23:59:59-05:00, which SQLite stores in UTC and Doctrine then cannot read. */
    private const string YEAR_TEN_THOUSAND = '@253402318799';

    /** What the clock is asked for while a book is built. */
    private const string BOOK = 'the book';

    /** @var list<string> */
    private array $fetched = [];

    /** @var array<string, string> */
    private array $pages = [];

    /** @var \Closure(string): void run in the middle of a step, with the address it fetches */
    private \Closure $duringStep;

    private int $secondsPerFetch = 0;
    private string $publishedAt = '2026-12-24 10:00:00';
    private string $directory;
    private MockClock $clock;
    private RecordingLogger $logger;
    private TtlRecordingLockFactory $lockFactory;
    private EpubExportFiles $files;
    private EpubExportSweep $sweep;
    private EpubExportRepository $exports;
    private EpubExportArticleRepository $articles;
    private User $reader;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->duringStep = static function (): void {
        };
        $this->directory = sys_get_temp_dir() . '/epub-sweep-' . bin2hex(random_bytes(6));
        $this->clock = new MockClock('2026-12-25 10:00:00', 'UTC');
        $this->logger = new RecordingLogger();
        $this->files = new EpubExportFiles(new Filesystem(), $this->directory);
        $this->exports = self::getContainer()->get(EpubExportRepository::class);
        $this->articles = self::getContainer()->get(EpubExportArticleRepository::class);
        $this->sweep = $this->buildSweep(new InMemoryStore());
        $this->reader = $this->user('epub-sweep@example.com');
        $this->feed = $this->persistFeed('https://example.com/feed.xml');
        $this->subscribe($this->reader, $this->feed);
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testItBuildsAReadyBook(): void
    {
        $this->pages[self::PAGE_ONE] = $this->buildPage(self::FIRST_IMAGE);
        $exportId = $this->queueExport(self::PAGE_ONE, self::PAGE_TWO);

        $report = $this->sweepFor(20);

        $export = $this->requireStored($exportId);
        $book = $this->files->requireBook($export);
        self::assertSame(EpubExportStatus::Ready, $export->getStatus());
        self::assertSame(2, $export->getArticleCount());
        self::assertSame(filesize($book), $export->getSizeBytes());
        self::assertSame([], $this->articles->findAllForExport($export));
        self::assertDirectoryDoesNotExist($this->buildWorkDirectory($exportId));
        self::assertStringContainsString($this->buildImageName(self::FIRST_IMAGE), (string) file_get_contents($book));
        self::assertSame([self::PAGE_ONE, self::FIRST_IMAGE, self::PAGE_TWO], $this->fetched);
        self::assertSame(['steps' => 6, 'finished' => 1], $report->toLogContext());
        self::assertSame(RunVerdict::Worked, $report->runVerdict());
        self::assertSame(
            [[
                'level' => LogLevel::INFO,
                'message' => 'An EPUB export is ready.',
                'context' => ['export' => $exportId, 'articles' => 2, 'bytes' => $export->getSizeBytes()],
            ]],
            $this->logger->records,
        );
    }

    public function testAStepRecordsItsStartBeforeItsWork(): void
    {
        $this->pages[self::PAGE_ONE] = $this->buildPage(self::FIRST_IMAGE);
        $exportId = $this->queueExport(self::PAGE_ONE);
        $seen = [];
        $this->duringStep = function (string $address) use ($exportId, &$seen): void {
            $seen[$address] = [...$this->readExportRow($exportId), ...$this->readArticleStarts($exportId)];
        };

        $this->sweepFor(20);

        self::assertSame([
            self::PAGE_ONE => ['preparing', 0, 1],
            self::FIRST_IMAGE => ['preparing', 0, 1],
            self::BOOK => ['preparing', 1, 0],
        ], $seen);
    }

    public function testItStopsBetweenTwoImagesAndGoesOnThere(): void
    {
        $this->pages[self::PAGE_ONE] = $this->buildPage(self::FIRST_IMAGE, self::SECOND_IMAGE);
        $exportId = $this->queueExport(self::PAGE_ONE);
        $this->secondsPerFetch = 9;

        $report = $this->sweepFor(20);

        self::assertSame([self::PAGE_ONE, self::FIRST_IMAGE], $this->fetched);
        self::assertSame(1, $report->leftForTime);
        self::assertSame(RunVerdict::Worked, $report->runVerdict());
        self::assertSame(EpubExportStatus::Preparing, $this->requireStored($exportId)->getStatus());

        $this->fetched = [];
        $this->sweepFor(20);

        self::assertSame([self::SECOND_IMAGE], $this->fetched);
        self::assertSame(EpubExportStatus::Ready, $this->requireStored($exportId)->getStatus());
    }

    public function testAnImageOfTwoArticlesIsLoadedOnce(): void
    {
        $this->pages = array_fill_keys([self::PAGE_ONE, self::PAGE_TWO], $this->buildPage(self::FIRST_IMAGE));
        $this->queueExport(self::PAGE_ONE, self::PAGE_TWO);

        $this->sweepFor(20);

        self::assertSame([self::PAGE_ONE, self::FIRST_IMAGE, self::PAGE_TWO], $this->fetched);
    }

    public function testNothingStartsWithLessThanFiveSecondsLeft(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);

        $report = $this->sweepFor(4);

        self::assertSame(RunVerdict::OutOfTime, $report->runVerdict());
        self::assertSame(['queued', 0], $this->readExportRow($exportId));
        self::assertSame([0], $this->readArticleStarts($exportId));
        self::assertSame([], $this->fetched);
    }

    public function testAStepStartsWithExactlyFiveSecondsLeft(): void
    {
        $this->queueExport(self::PAGE_ONE);
        $this->secondsPerFetch = 1;

        self::assertSame(1, $this->sweepFor(5)->steps);
    }

    public function testNothingWaitingIsNothingDue(): void
    {
        $report = $this->sweepFor(0);

        self::assertEquals(EpubExportSweepReportModel::none(), $report);
        self::assertSame(RunVerdict::NothingDue, $report->runVerdict());
    }

    public function testASecondSweepAtTheSameTimeDoesNothing(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);
        $second = null;
        $this->duringStep = function (string $address) use (&$second): void {
            $second ??= $this->sweepFor(20);
        };

        $first = $this->sweepFor(20);

        self::assertEquals(EpubExportSweepReportModel::none(), $second);
        self::assertSame(1, $first->finished);
        self::assertSame([self::PAGE_ONE], $this->fetched);
        self::assertSame(EpubExportStatus::Ready, $this->requireStored($exportId)->getStatus());
    }

    public function testTheLockIsHeldForThreeMinutesAndReleased(): void
    {
        $this->queueExport(self::PAGE_ONE);

        $this->sweepFor(20);

        self::assertSame(180.0, $this->lockFactory->lastTtlFor(self::LOCK_NAME));
        self::assertTrue($this->lockFactory->createLock(self::LOCK_NAME)->acquire());
    }

    public function testASweepThatLostTheLockStops(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);
        $this->sweep = $this->buildSweep(new LockLostAfterFirstRefreshStore(new InMemoryStore()));

        $report = $this->sweepFor(20);

        self::assertEquals(EpubExportSweepReportModel::none(), $report);
        self::assertSame(['queued', 0], $this->readExportRow($exportId));
        self::assertSame([LogLevel::WARNING], array_column($this->logger->records, 'level'));
    }

    public function testAPageThatCrashesTwiceFallsBackToTheFeedsText(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);
        $this->crashAt(self::PAGE_ONE);

        $this->sweepFor(20);
        $this->sweepFor(20);
        $report = $this->sweepFor(20);

        self::assertSame(1, $report->finished);
        self::assertSame([self::PAGE_ONE, self::PAGE_ONE], $this->fetched);
        self::assertStringContainsString('From the feed', $this->readBookText($exportId));
    }

    public function testAnImageThatCrashesTwiceIsLeftOut(): void
    {
        $this->pages[self::PAGE_ONE] = $this->buildPage(self::FIRST_IMAGE, self::SECOND_IMAGE);
        $exportId = $this->queueExport(self::PAGE_ONE);
        $this->crashAt(self::FIRST_IMAGE);

        $this->sweepFor(20);
        $this->sweepFor(20);
        $report = $this->sweepFor(20);

        self::assertSame(1, $report->finished);
        self::assertSame([self::PAGE_ONE, self::FIRST_IMAGE, self::FIRST_IMAGE, self::SECOND_IMAGE], $this->fetched);
        $book = (string) file_get_contents($this->files->requireBook($this->requireStored($exportId)));
        self::assertStringNotContainsString($this->buildImageName(self::FIRST_IMAGE), $book);
        self::assertStringContainsString($this->buildImageName(self::SECOND_IMAGE), $book);
    }

    public function testAFinishedStepGivesTheNextOneAllItsStarts(): void
    {
        $this->pages[self::PAGE_ONE] = $this->buildPage(self::FIRST_IMAGE);
        $exportId = $this->queueExport(self::PAGE_ONE);
        $this->crashAt(self::PAGE_ONE);
        $this->sweepFor(20);
        $this->crashAt(self::FIRST_IMAGE);
        $this->sweepFor(20);
        self::assertSame([1], $this->readArticleStarts($exportId));
        $this->crashAt('nothing');

        $this->sweepFor(20);

        $book = (string) file_get_contents($this->files->requireBook($this->requireStored($exportId)));
        self::assertStringContainsString($this->buildImageName(self::FIRST_IMAGE), $book);
    }

    public function testAThirdCrashFailsTheExportAndTheNextOneIsBuilt(): void
    {
        $stuckId = $this->queueExport(self::PAGE_ONE);
        $nextId = $this->queueExport(self::PAGE_TWO);
        $this->blockPath($this->buildChapterPath($stuckId, 0));
        for ($crash = 1; $crash <= 3; $crash++) {
            self::assertTrue($this->sweepFor(20)->failed);
            self::assertSame([$crash], $this->readArticleStarts($stuckId));
        }

        $report = $this->sweepFor(20);

        self::assertSame(2, $report->finished);
        self::assertSame(RunVerdict::Worked, $report->runVerdict());
        self::assertSame(EpubExportStatus::Failed, $this->requireStored($stuckId)->getStatus());
        self::assertSame(EpubExportStatus::Ready, $this->requireStored($nextId)->getStatus());
        self::assertContainsEquals([
            'level' => LogLevel::INFO,
            'message' => 'An EPUB export failed.',
            'context' => ['export' => $stuckId, 'articles' => 1],
        ], $this->logger->records);
    }

    public function testABookThatCannotBeWrittenThreeTimesFails(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);
        $this->blockPath($this->buildExportDirectory($exportId) . '/book.epub');
        for ($crash = 1; $crash <= 3; $crash++) {
            self::assertTrue($this->sweepFor(20)->failed);
            self::assertSame(['preparing', $crash], $this->readExportRow($exportId));
        }

        $this->sweepFor(20);

        self::assertSame(EpubExportStatus::Failed, $this->requireStored($exportId)->getStatus());
        self::assertDirectoryExists($this->buildWorkDirectory($exportId));
    }

    public function testCrashesOfAnArticleThatIsGoneDoNotCountAgainstTheBook(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE, self::PAGE_TWO);
        $this->blockPath($this->buildChapterPath($exportId, 1));
        for ($crash = 1; $crash <= 3; $crash++) {
            self::assertTrue($this->sweepFor(20)->failed);
        }
        $this->deleteEntry($exportId, 1);

        $this->sweepFor(20);

        self::assertSame(EpubExportStatus::Ready, $this->requireStored($exportId)->getStatus());
    }

    public function testACrashEndsTheSweepWithAFailedReport(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);
        $this->queueExport(self::PAGE_TWO);
        $this->crashAt(self::PAGE_ONE);

        $report = $this->sweepFor(20);

        self::assertSame(['steps' => 1, 'finished' => 0], $report->toLogContext());
        self::assertSame(RunVerdict::Failed, $report->runVerdict());
        self::assertSame([self::PAGE_ONE], $this->fetched);
        self::assertSame([1], $this->readArticleStarts($exportId));
        self::assertCount(1, $this->logger->records);
        self::assertSame(LogLevel::ERROR, $this->logger->records[0]['level']);
        self::assertSame($exportId, $this->logger->records[0]['context']['export']);
        self::assertInstanceOf(\RuntimeException::class, $this->logger->records[0]['context']['exception']);
        self::assertTrue($this->lockFactory->createLock(self::LOCK_NAME)->acquire());
    }

    public function testACrashThatClosesTheManagerLeavesAUsableOneWithoutItsChanges(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);
        $this->duringStep = function () use ($exportId): void {
            $this->requireStored($exportId)->fail();
            $this->entityManager->close();

            throw new \RuntimeException('crash');
        };

        self::assertTrue($this->sweepFor(20)->failed);

        self::assertTrue($this->entityManager->isOpen());
        $this->entityManager->flush();
        self::assertSame(['preparing', 0], $this->readExportRow($exportId));
        $this->crashAt('nothing');
        self::assertSame(1, $this->sweepFor(20)->finished);
    }

    public function testAHalfDoneChangeOfACrashedStepIsNotStored(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);
        $this->duringStep = function () use ($exportId): void {
            $this->requireStored($exportId)->fail();

            throw new \RuntimeException('crash');
        };

        $this->sweepFor(20);
        $this->entityManager->flush();

        self::assertSame(['preparing', 0], $this->readExportRow($exportId));
    }

    public function testAChapterLeftByAKilledProcessIsNotReadAgain(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);
        $export = $this->requireStored($exportId);
        $this->articles->findAllForExport($export)[0]->recordStart();
        $this->entityManager->flush();
        $publishedAt = new \DateTimeImmutable('2026-12-24 10:00:00');
        $this->files->saveChapter($export, $this->findEntryId($exportId, 0), new EpubChapterModel(
            'Title',
            'Feed',
            null,
            $publishedAt,
            self::PAGE_ONE,
            null,
            $this->buildPage(self::FIRST_IMAGE),
            null,
        ));

        $this->sweepFor(20);

        self::assertSame([self::FIRST_IMAGE], $this->fetched);
        self::assertSame(EpubExportStatus::Ready, $this->requireStored($exportId)->getStatus());
    }

    public function testAnArticleWithAZeroDateEndsInAReadyBook(): void
    {
        $this->skipUnlessSqlite();
        $this->secondsPerFetch = 1;
        $this->publishedAt = '0000-00-00 00:00:00';
        $exportId = $this->queueExport(self::PAGE_ONE);
        $this->entityManager->clear();

        $report = $this->sweepFor(20);

        self::assertSame([self::PAGE_ONE], $this->fetched);
        self::assertSame(1, $report->finished);
        self::assertStringContainsString('December 2, 2', $this->readBookText($exportId));
    }

    public function testAChapterThatNeverReadsBackFailsItsExportAndTheNextOneIsBuilt(): void
    {
        $this->secondsPerFetch = 1;
        $stuckId = $this->queueExport(self::PAGE_ONE);
        $nextId = $this->queueExport(self::PAGE_TWO);
        $this->breakWritesTo($this->buildChapterPath($stuckId, 0));

        for ($crash = 1; $crash <= 3; $crash++) {
            $report = $this->sweepFor(20);
            self::assertSame([1, true], [$report->steps, $report->failed]);
            self::assertSame([$crash], $this->readArticleStarts($stuckId));
        }
        self::assertSame([self::PAGE_ONE, self::PAGE_ONE], $this->fetched);
        self::assertInstanceOf(
            UnreadableEpubChapterException::class,
            $this->logger->records[0]['context']['exception'] ?? null,
        );

        $this->sweepFor(20);

        self::assertSame(EpubExportStatus::Failed, $this->requireStored($stuckId)->getStatus());
        self::assertSame(EpubExportStatus::Ready, $this->requireStored($nextId)->getStatus());
    }

    public function testAnArticleThatCannotBeLoadedFailsItsExportAndTheNextOneIsBuilt(): void
    {
        $this->skipUnlessSqlite();
        $this->publishedAt = self::YEAR_TEN_THOUSAND;
        $stuckId = $this->queueExport(self::PAGE_ONE);
        $this->publishedAt = '2026-12-24 10:00:00';
        $nextId = $this->queueExport(self::PAGE_TWO);
        $this->entityManager->clear();

        for ($crash = 1; $crash <= 3; $crash++) {
            self::assertTrue($this->sweepFor(20)->failed);
            self::assertSame([$crash], $this->readArticleStarts($stuckId));
        }
        self::assertInstanceOf(InvalidFormat::class, $this->logger->records[0]['context']['exception'] ?? null);

        $report = $this->sweepFor(20);

        self::assertSame(2, $report->finished);
        self::assertSame([self::PAGE_TWO], $this->fetched);
        self::assertSame(EpubExportStatus::Failed, $this->requireStored($stuckId)->getStatus());
        self::assertSame(EpubExportStatus::Ready, $this->requireStored($nextId)->getStatus());
    }

    public function testAnAccountThatCannotBeLoadedForTheBookFailsItsExportAndTheNextOneIsBuilt(): void
    {
        $this->skipUnlessSqlite();
        $stuckId = $this->queueExport(self::PAGE_ONE);
        $brokenId = $this->reader->requireId();
        $this->reader = $this->user('epub-sweep-next@example.com');
        $this->subscribe($this->reader, $this->feed);
        $nextId = $this->queueExport(self::PAGE_TWO);
        $this->duringStep = function (string $address) use ($brokenId): void {
            if ($address === self::PAGE_ONE) {
                $this->entityManager->getConnection()->executeStatement(
                    "UPDATE app_user SET created_at = '10000-01-01 04:59:59' WHERE id = ?",
                    [$brokenId],
                );
            }
        };

        for ($crash = 1; $crash <= 3; $crash++) {
            self::assertTrue($this->sweepFor(20)->failed);
            self::assertSame(['preparing', $crash], $this->readExportRow($stuckId));
        }
        $report = $this->sweepFor(20);

        self::assertSame(2, $report->finished);
        self::assertSame(['failed', 3], $this->readExportRow($stuckId));
        self::assertSame(['ready', 1], $this->readExportRow($nextId));
    }

    public function testAnArticleThatUsedUpItsStartsFailsTheExportEvenWhenItIsOutOfSight(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);
        $hidden = $this->persistArticle($this->persistFeed('https://other.example/feed.xml'), self::PAGE_TWO);
        $article = new EpubExportArticle($this->requireStored($exportId), $hidden, 1);
        for ($start = 1; $start <= EpubExport::MAX_STARTS; $start++) {
            $article->recordStart();
        }
        $this->entityManager->persist($article);
        $this->entityManager->flush();

        $this->sweepFor(20);

        self::assertSame(EpubExportStatus::Failed, $this->requireStored($exportId)->getStatus());
    }

    public function testABookLeftByAKilledProcessIsWrittenAgain(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);
        $export = $this->requireStored($exportId);
        $export->recordStart();
        $this->entityManager->flush();
        new Filesystem()->dumpFile($this->buildExportDirectory($exportId) . '/book.epub', 'left behind');
        new Filesystem()->dumpFile($this->buildExportDirectory($exportId) . '/book.epub.part', 'half');

        $this->sweepFor(20);

        self::assertStringContainsString('Page text', $this->readBookText($exportId));
        self::assertFileDoesNotExist($this->buildExportDirectory($exportId) . '/book.epub.part');
    }

    public function testARetriedExportKeepsItsChapters(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE, self::PAGE_TWO);
        $this->blockPath($this->buildChapterPath($exportId, 1));
        for ($sweep = 1; $sweep <= 4; $sweep++) {
            $this->sweepFor(20);
        }
        self::assertSame(EpubExportStatus::Failed, $this->requireStored($exportId)->getStatus());
        new Filesystem()->remove($this->buildChapterPath($exportId, 1));
        $this->fetched = [];

        $this->buildQueue()->retry($this->requireStored($exportId));
        $this->sweepFor(20);

        self::assertSame([self::PAGE_TWO], $this->fetched);
        $export = $this->requireStored($exportId);
        self::assertSame(EpubExportStatus::Ready, $export->getStatus());
        self::assertSame(2, $export->getArticleCount());
    }

    public function testAnExportWhoseArticlesAreAllGoneFails(): void
    {
        $emptyId = $this->queueExport(self::PAGE_ONE);
        $nextId = $this->queueExport(self::PAGE_TWO);
        $this->deleteEntry($emptyId, 0);

        $this->sweepFor(20);

        self::assertSame(EpubExportStatus::Failed, $this->requireStored($emptyId)->getStatus());
        self::assertSame(EpubExportStatus::Ready, $this->requireStored($nextId)->getStatus());
        self::assertFileDoesNotExist($this->buildExportDirectory($emptyId) . '/book.epub');
    }

    public function testARemovedArticleLowersTheCount(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE, self::PAGE_TWO, self::PAGE_THREE);
        $this->deleteEntry($exportId, 1);

        $this->sweepFor(20);

        self::assertSame(2, $this->requireStored($exportId)->getArticleCount());
        self::assertSame([self::PAGE_ONE, self::PAGE_THREE], $this->fetched);
    }

    public function testAnArticleOfAnEndedSubscriptionIsLeftOut(): void
    {
        $otherFeed = $this->persistFeed('https://other.example/feed.xml');
        $exportId = $this->queueExport(self::PAGE_ONE);
        $hidden = $this->persistArticle($otherFeed, self::PAGE_TWO);
        $this->entityManager->persist(new EpubExportArticle($this->requireStored($exportId), $hidden, 1));
        $this->entityManager->flush();

        $this->sweepFor(20);

        self::assertSame(1, $this->requireStored($exportId)->getArticleCount());
        self::assertSame([self::PAGE_ONE], $this->fetched);
    }

    #[DataProvider('steps')]
    public function testAnExportDeletedDuringAStepLeavesNoFiles(string $address): void
    {
        $this->pages[self::PAGE_ONE] = $this->buildPage(self::FIRST_IMAGE);
        $exportId = $this->queueExport(self::PAGE_ONE);
        $nextId = $this->queueExport(self::PAGE_TWO);
        $this->deleteOnceAt($address, $exportId, 'DELETE FROM epub_export WHERE id = ?', $exportId);

        $report = $this->sweepFor(20);

        self::assertFalse($report->failed);
        self::assertDirectoryDoesNotExist($this->buildExportDirectory($exportId));
        self::assertNull($this->exports->find($exportId));
        self::assertSame(0, $this->articles->count());
        self::assertSame(EpubExportStatus::Ready, $this->requireStored($nextId)->getStatus());
    }

    #[DataProvider('steps')]
    public function testAnAccountDeletedDuringAStepLeavesNoFiles(string $address): void
    {
        $this->pages[self::PAGE_ONE] = $this->buildPage(self::FIRST_IMAGE);
        $exportId = $this->queueExport(self::PAGE_ONE);
        $this->deleteOnceAt($address, $exportId, 'DELETE FROM app_user WHERE id = ?', $this->reader->requireId());

        $report = $this->sweepFor(20);

        self::assertFalse($report->failed);
        self::assertDirectoryDoesNotExist($this->buildExportDirectory($exportId));
        self::assertSame(0, $this->exports->count());
        self::assertSame(0, $this->articles->count());
    }

    /** @return iterable<string, array{string}> */
    public static function steps(): iterable
    {
        yield 'reading a page' => [self::PAGE_ONE];
        yield 'loading an image' => [self::FIRST_IMAGE];
        yield 'writing the book' => [self::BOOK];
    }

    public function testAStepThatCrashesBecauseItsExportWasDeletedIsNoFailure(): void
    {
        $exportId = $this->queueExport(self::PAGE_ONE);
        $connection = $this->entityManager->getConnection();
        $this->duringStep = function () use ($connection, $exportId): void {
            $connection->executeStatement('DELETE FROM epub_export WHERE id = ?', [$exportId]);
            new Filesystem()->dumpFile($this->buildWorkDirectory($exportId) . '/left', 'left');

            throw new \RuntimeException('crash');
        };

        $report = $this->sweepFor(20);

        self::assertDirectoryDoesNotExist($this->buildExportDirectory($exportId));
        self::assertFalse($report->failed);
        self::assertSame([], $this->logger->records);
    }

    private function sweepFor(int $seconds): EpubExportSweepReportModel
    {
        return $this->sweep->sweep($this->clock->now()->modify("+$seconds seconds"));
    }

    private function visit(string $address): void
    {
        ($this->duringStep)($address);
    }

    private function fetch(string $address): void
    {
        $this->fetched[] = $address;
        $this->clock->sleep($this->secondsPerFetch);
        $this->visit($address);
    }

    private function crashAt(string $crashing): void
    {
        $this->duringStep = static function (string $address) use ($crashing): void {
            if ($address === $crashing) {
                throw new \RuntimeException('crash');
            }
        };
    }

    /** As another process deletes: files first, then the row, past this process's entity manager. */
    private function deleteOnceAt(string $deletingAt, int $exportId, string $sql, int $rowId): void
    {
        $directory = $this->buildExportDirectory($exportId);
        $this->duringStep = function (string $address) use ($deletingAt, $directory, $sql, $rowId): void {
            if ($address === $deletingAt) {
                new Filesystem()->remove($directory);
                $this->entityManager->getConnection()->executeStatement($sql, [$rowId]);
            }
        };
    }

    private function buildPage(string ...$imageUrls): string
    {
        $images = array_map(static fn (string $url): string => \sprintf('<img src="%s" alt="">', $url), $imageUrls);

        return '<p>Page text</p>' . implode('', $images);
    }

    private function queueExport(string ...$urls): int
    {
        $export = new EpubExport(
            $this->reader,
            'Secret list',
            'secret-list.epub',
            \count($urls),
            new \DateTimeImmutable('2026-12-25 09:00:00'),
        );
        $this->entityManager->persist($export);
        foreach (array_values($urls) as $position => $url) {
            $this->entityManager->persist(
                new EpubExportArticle($export, $this->persistArticle($this->feed, $url), $position),
            );
        }
        $this->entityManager->flush();

        return $export->requireId();
    }

    private function persistArticle(Feed $feed, string $url): Entry
    {
        $at = new \DateTimeImmutable($this->publishedAt);
        $entry = new Entry($feed, uniqid('guid-', true), $url, 'Secret title', $at, $at);
        $entry->recordText(new EntryText(null, '<p>From the feed</p>'));
        $this->entityManager->persist($entry);

        return $entry;
    }

    private function requireStored(int $exportId): EpubExport
    {
        return $this->exports->find($exportId) ?? self::fail('The export is gone.');
    }

    /** @return array{string, int} status and starts as another process sees them */
    private function readExportRow(int $exportId): array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT status, starts FROM epub_export WHERE id = ?',
            [$exportId],
        );
        self::assertIsArray($row);
        self::assertIsString($row['status']);
        self::assertIsNumeric($row['starts']);

        return [$row['status'], (int) $row['starts']];
    }

    /** @return list<int> by position, as another process sees them */
    private function readArticleStarts(int $exportId): array
    {
        return array_map(intval(...), $this->readArticleColumn('starts', $exportId));
    }

    private function findEntryId(int $exportId, int $position): int
    {
        return (int) $this->readArticleColumn('entry_id', $exportId)[$position];
    }

    /** @return list<string> */
    private function readArticleColumn(string $column, int $exportId): array
    {
        $values = $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT $column FROM epub_export_article WHERE export_id = ? ORDER BY position",
            [$exportId],
        );

        return array_map(static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '', $values);
    }

    private function deleteEntry(int $exportId, int $position): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM entry WHERE id = ?',
            [$this->findEntryId($exportId, $position)],
        );
        $this->entityManager->clear();
    }

    /** A directory that is not empty, so no file can take its place. */
    private function blockPath(string $path): void
    {
        new Filesystem()->dumpFile($path . '/blocked', 'blocked');
    }

    private function breakWritesTo(string $brokenPath): void
    {
        $filesystem = new class ($brokenPath) extends Filesystem {
            public function __construct(private readonly string $brokenPath)
            {
            }

            public function dumpFile(string $filename, $content): void
            {
                parent::dumpFile($filename, $filename === $this->brokenPath ? 'broken' : $content);
            }
        };
        $this->files = new EpubExportFiles($filesystem, $this->directory);
        $this->sweep = $this->buildSweep(new InMemoryStore());
    }

    private function buildExportDirectory(int $exportId): string
    {
        return $this->directory . '/' . $this->reader->requireId() . '/' . $exportId;
    }

    private function buildWorkDirectory(int $exportId): string
    {
        return $this->buildExportDirectory($exportId) . '/work';
    }

    private function buildChapterPath(int $exportId, int $position): string
    {
        return \sprintf(
            '%s/chapters/%d.json',
            $this->buildWorkDirectory($exportId),
            $this->findEntryId($exportId, $position),
        );
    }

    private function buildImageName(string $address): string
    {
        return 'OEBPS/images/' . sha1($address) . '.jpg';
    }

    private function readBookText(int $exportId): string
    {
        $archive = new \ZipArchive();
        self::assertTrue($archive->open($this->files->requireBook($this->requireStored($exportId))));

        return (string) $archive->getFromName('OEBPS/article-001.xhtml');
    }

    private function buildSweep(PersistingStoreInterface $lockStore): EpubExportSweep
    {
        $this->lockFactory = new TtlRecordingLockFactory($lockStore);

        return new EpubExportSweep(
            $this->buildStep(),
            $this->exports,
            $this->files,
            $this->lockFactory,
            $this->entityManager,
            new ManagerReopener($this->registry()),
            $this->clock,
            $this->logger,
        );
    }

    private function buildStep(): EpubExportStep
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $bodyConverter = new EpubBodyConverter($translator, self::getContainer()->get(EmbedProviders::class));
        $bookClock = $this->createStub(ClockInterface::class);
        $bookClock->method('now')->willReturnCallback(function (): \DateTimeImmutable {
            $this->visit(self::BOOK);

            return $this->clock->now();
        });

        return new EpubExportStep(
            $this->articles,
            self::getContainer()->get(EntryListRepository::class),
            new EpubArticlePreparation(
                $this->buildChapterReader($translator),
                $bodyConverter,
                $this->buildImageLoader(),
                $this->files,
            ),
            new EpubBookFactory($this->files, $bodyConverter, new NaiveUtcClock($bookClock)),
            new EpubWriter(self::getContainer()->get(Environment::class), $translator),
            $this->files,
            $this->entityManager,
            $this->logger,
        );
    }

    private function buildChapterReader(TranslatorInterface $translator): EpubChapterReader
    {
        $extractor = $this->createStub(ArticleExtractorInterface::class);
        $extractor->method('extract')->willReturnCallback(function (string $url): ExtractionResultModel {
            $this->fetch($url);

            return ExtractionResultModel::ok($url, 'Page', null, null, $this->pages[$url] ?? $this->buildPage(), null);
        });

        return new EpubChapterReader(
            new EntryArticleReader($extractor, new ExtractionCoverageGate(), new PageSiteIcon()),
            new EpubFeedTextComposer(
                new OriginalHeroResolver(new HeroImageSelector()),
                ThreadChains::repository($this->entityManager),
                self::getContainer()->get(LinkCardRepository::class),
                $translator,
                new ServedHtmlSanitizer(),
            ),
        );
    }

    private function buildImageLoader(): EpubImageLoader
    {
        $imageProxy = $this->createStub(ImageProxyInterface::class);
        $imageProxy->method('fetch')->willReturnCallback(function (string $url): ProxiedImageModel {
            $this->fetch($url);

            return new ProxiedImageModel(PngImageFactory::bytes(4, 4), 'image/png');
        });

        return new EpubImageLoader($imageProxy, new GdImageFitter(), $this->logger);
    }

    private function buildQueue(): EpubExportQueue
    {
        $container = self::getContainer();

        return new EpubExportQueue(
            $this->exports,
            $this->articles,
            new EpubSelectionRepository(
                $container->get(EntryScopePredicates::class),
                $container->get(DuplicateCollapseDql::class),
                $container->get(EntryProjection::class),
            ),
            new EpubExportName($container->get(TranslatorInterface::class)),
            $this->files,
            new NaiveUtcClock($this->clock),
            $this->entityManager,
        );
    }
}
