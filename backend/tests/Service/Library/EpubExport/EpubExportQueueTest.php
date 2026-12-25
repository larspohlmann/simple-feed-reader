<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport;

use App\Entity\Entry;
use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\EntryView;
use App\Enum\EpubExportStatus;
use App\Enum\ListOrder;
use App\Repository\DuplicateCollapseDql;
use App\Repository\EntryProjection;
use App\Repository\EntryScopePredicates;
use App\Repository\EpubExportArticleRepository;
use App\Repository\EpubExportRepository;
use App\Repository\EpubSelectionRepository;
use App\Repository\LabelScope;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\EpubExport\EpubExportFiles;
use App\Service\Library\EpubExport\EpubExportName;
use App\Service\Library\EpubExport\EpubExportQueue;
use App\Service\Library\EpubExport\Exception\EmptyEpubExportException;
use App\Service\Library\EpubExport\Exception\EpubExportNotFailedException;
use App\Service\Library\EpubExport\Exception\TooManyWaitingEpubExportsException;
use App\Service\Library\EpubExport\Model\EpubExportLimitsModel;
use App\Service\Library\SavedListExport\Model\SavedListScopeModel;
use App\Tests\DbTestCase;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\RefusesEpubRemovals;
use App\Tests\Support\SeedsUsers;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EpubExportQueueTest extends DbTestCase
{
    use NamesLabels;
    use RefusesEpubRemovals;
    use SeedsUsers;

    private const string NOW = '2026-12-25 10:00:00';

    private string $directory;
    private EpubExportFiles $files;
    private EpubExportQueue $queue;
    private EpubExportRepository $exports;
    private EpubExportArticleRepository $articles;
    private User $reader;
    private Label $label;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/epub-exports-' . bin2hex(random_bytes(6));
        $this->files = new EpubExportFiles(new Filesystem(), $this->directory);
        $this->exports = self::getContainer()->get(EpubExportRepository::class);
        $this->articles = self::getContainer()->get(EpubExportArticleRepository::class);
        $this->queue = $this->buildQueue($this->files);
        $this->reader = $this->user('epub-queue@example.com');
        $this->feed = new Feed('https://example.com/feed.xml');
        $this->entityManager->persist($this->feed);
        $this->entityManager->persist(
            new Subscription($this->reader, $this->feed, new \DateTimeImmutable('2026-01-01 00:00:00')),
        );
        $this->entityManager->flush();
        $this->label = $this->labelNamed($this->reader, 'Reading list');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    public function testItStoresTheArticlesInOrder(): void
    {
        $older = $this->labelled('2026-12-20 10:00:00');
        $newer = $this->labelled('2026-12-24 10:00:00');
        $this->labelled('2026-12-01 10:00:00');

        $export = $this->queueLabel();

        $this->entityManager->clear();
        $stored = $this->exports->requireOneForUser($this->reader->requireId(), $export->requireId());
        self::assertSame('Reading list', $stored->getName());
        self::assertSame('simplefeedreader-labels-reading-list-20261225.epub', $stored->getFilename());
        self::assertSame(EpubExportStatus::Queued, $stored->getStatus());
        self::assertSame(2, $stored->getArticleCount());
        self::assertSame(self::NOW, $stored->getCreatedAt()->format('Y-m-d H:i:s'));
        self::assertSame(
            [[0, $newer->requireId()], [1, $older->requireId()]],
            array_map(
                static fn (EpubExportArticle $article): array
                    => [$article->getPosition(), $article->getEntry()->requireId()],
                $this->articles->findAllForExport($stored),
            ),
        );
    }

    public function testNothingToExportQueuesNothing(): void
    {
        $this->labelled('2026-12-01 10:00:00');

        try {
            $this->queueLabel();
            self::fail('Nothing is recent enough.');
        } catch (EmptyEpubExportException) {
        }

        self::assertSame(0, $this->exports->count());
    }

    public function testTheTwentySixthExportRemovesTheOldestFinishedOne(): void
    {
        $this->labelled('2026-12-24 10:00:00');
        $oldest = $this->seedExports($this->reader, 1, EpubExportStatus::Ready)[0];
        $this->saveBook($oldest);
        $second = $this->seedExports($this->reader, 24, EpubExportStatus::Ready)[0];
        $this->saveBook($second);
        $oldestId = $oldest->requireId();

        $this->queueLabel();

        self::assertSame(25, $this->exports->count());
        self::assertNull($this->exports->find($oldestId));
        self::assertDirectoryDoesNotExist($this->directory . '/' . $this->reader->requireId() . '/' . $oldestId);
        self::assertFileExists($this->files->requireBook($second));
    }

    public function testAnUnfinishedExportIsNeverRemoved(): void
    {
        $this->labelled('2026-12-24 10:00:00');
        $queuedId = $this->seedExports($this->reader, 1, EpubExportStatus::Queued)[0]->requireId();
        $ready = $this->seedExports($this->reader, 24, EpubExportStatus::Ready);
        $oldestReadyId = $ready[0]->requireId();

        $this->queueLabel();

        self::assertSame(25, $this->exports->count());
        self::assertNotNull($this->exports->find($queuedId));
        self::assertNull($this->exports->find($oldestReadyId));
    }

    public function testWithTwentyFiveWaitingANewOneIsRefused(): void
    {
        $this->labelled('2026-12-24 10:00:00');
        $this->seedExports($this->reader, 25, EpubExportStatus::Queued);

        try {
            $this->queueLabel();
            self::fail('25 exports are waiting.');
        } catch (TooManyWaitingEpubExportsException) {
        }

        self::assertSame(25, $this->exports->count());
    }

    public function testAnotherUsersExportsDoNotCount(): void
    {
        $this->labelled('2026-12-24 10:00:00');
        $this->seedExports($this->user('epub-other@example.com'), 25, EpubExportStatus::Queued);

        $this->queueLabel();

        self::assertSame(26, $this->exports->count());
    }

    public function testRetryKeepsPreparedArticlesAndClearsTheStarts(): void
    {
        $this->labelled('2026-12-23 10:00:00');
        $this->labelled('2026-12-24 10:00:00');
        $export = $this->queueLabel();
        [$prepared, $stuck] = $this->articles->findAllForExport($export);
        $prepared->markPrepared();
        $stuck->recordStart();
        $export->recordStart();
        $export->fail();
        $this->entityManager->flush();

        $this->queue->retry($export);

        $this->entityManager->clear();
        $stored = $this->exports->requireOneForUser($this->reader->requireId(), $export->requireId());
        self::assertSame(EpubExportStatus::Queued, $stored->getStatus());
        self::assertSame(0, $stored->getStarts());
        [$prepared, $stuck] = $this->articles->findAllForExport($stored);
        self::assertTrue($prepared->isPrepared());
        self::assertFalse($stuck->isPrepared());
        self::assertSame(0, $stuck->getStarts());
    }

    public function testOnlyAFailedExportCanBeRetried(): void
    {
        $export = $this->seedExports($this->reader, 1, EpubExportStatus::Ready)[0];

        $this->expectException(EpubExportNotFailedException::class);
        $this->queue->retry($export);
    }

    public function testDeletingRemovesRowsAndFiles(): void
    {
        $this->labelled('2026-12-24 10:00:00');
        $export = $this->queueLabel();
        $this->saveBook($export);
        $exportDirectory = $this->directory . '/' . $this->reader->requireId() . '/' . $export->requireId();

        $this->queue->delete($export);

        self::assertSame(0, $this->exports->count());
        self::assertSame(0, $this->articles->count());
        self::assertDirectoryDoesNotExist($exportDirectory);
    }

    public function testAFailedFileRemovalKeepsTheRow(): void
    {
        $export = $this->seedExports($this->reader, 1, EpubExportStatus::Ready)[0];
        $queue = $this->buildQueue($this->buildUnremovableEpubFiles());

        try {
            $queue->delete($export);
            self::fail('The storage error must reach the caller.');
        } catch (IOException) {
        }

        $this->entityManager->clear();
        self::assertSame(1, $this->exports->count());
    }

    private function buildQueue(EpubExportFiles $files): EpubExportQueue
    {
        $container = self::getContainer();
        $translator = $container->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorInterface::class, $translator);
        $predicates = $container->get(EntryScopePredicates::class);
        self::assertInstanceOf(EntryScopePredicates::class, $predicates);
        $collapse = $container->get(DuplicateCollapseDql::class);
        self::assertInstanceOf(DuplicateCollapseDql::class, $collapse);
        $projection = $container->get(EntryProjection::class);
        self::assertInstanceOf(EntryProjection::class, $projection);

        return new EpubExportQueue(
            $this->exports,
            $this->articles,
            new EpubSelectionRepository($predicates, $collapse, $projection),
            new EpubExportName($translator),
            $files,
            new NaiveUtcClock(new MockClock(self::NOW, 'UTC')),
            $this->entityManager,
        );
    }

    private function queueLabel(): EpubExport
    {
        $scope = new SavedListScopeModel(
            EntryView::Labeled,
            LabelScope::forLabel($this->label->requireId()),
            $this->label->requireId(),
            $this->label->getName(),
            ListOrder::NewestFirst,
        );

        return $this->queue->queue($this->reader, $scope, new EpubExportLimitsModel(7, 25));
    }

    private function labelled(string $publishedAt): Entry
    {
        $at = new \DateTimeImmutable($publishedAt);
        $guid = bin2hex(random_bytes(6));
        $entry = new Entry($this->feed, $guid, "https://example.com/$guid", $guid, $at, $at);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();
        $this->attachLabel($this->label, $entry);

        return $entry;
    }

    /** @return list<EpubExport> oldest first */
    private function seedExports(User $user, int $count, EpubExportStatus $status): array
    {
        $exports = [];
        for ($index = 0; $index < $count; $index++) {
            $export = new EpubExport($user, 'Saved', 'saved.epub', 1, new \DateTimeImmutable(self::NOW));
            if ($status === EpubExportStatus::Ready) {
                $export->finish(1, 4);
            }
            $this->entityManager->persist($export);
            $exports[] = $export;
        }
        $this->entityManager->flush();

        return $exports;
    }

    private function saveBook(EpubExport $export): void
    {
        $this->files->saveBook($export, static function (string $path): void {
            file_put_contents($path, 'book');
        });
    }
}
