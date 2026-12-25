<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\EpubExportArticleRepository;
use App\Service\Library\EpubExport\Factory\EpubBookFactory;
use App\Service\Library\EpubExport\Model\EpubBookModel;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/** Does the next step of one export: a part of its next article, or, once all are prepared, the book. */
final readonly class EpubExportStep
{
    public function __construct(
        private EpubExportArticleRepository $articles,
        private EntryListRepository $entryList,
        private EpubArticlePreparation $articlePreparation,
        private EpubBookFactory $bookFactory,
        private EpubWriter $writer,
        private EpubExportFiles $files,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    public function runNext(EpubExport $export): void
    {
        $article = $this->articles->findNextUnprepared($export);
        if ($article === null) {
            $this->completeBook($export);

            return;
        }

        $row = $this->findRow($export, $article);
        if ($row === null) {
            $this->removeArticle($article);
        } elseif ($article->getStarts() >= EpubExport::MAX_STARTS) {
            $this->failExport($export);
        } else {
            $this->articlePreparation->prepareNextPart($export, $article, $row);
        }
    }

    /** Null once the export's user can no longer see the article. */
    private function findRow(EpubExport $export, EpubExportArticle $article): ?EntryListRow
    {
        $rows = $this->entryList->findCompletionRowsForUser(
            $export->getUser()->requireId(),
            [$article->getEntry()->requireId()],
        );

        return $rows[0] ?? null;
    }

    private function removeArticle(EpubExportArticle $article): void
    {
        $this->entityManager->remove($article);
        $this->entityManager->flush();
    }

    private function completeBook(EpubExport $export): void
    {
        if ($export->getStarts() >= EpubExport::MAX_STARTS) {
            $this->failExport($export);

            return;
        }
        $export->recordStart();
        $this->entityManager->flush();

        $book = $this->bookFactory->buildBook($export, $this->articles->findAllForExport($export));
        if ($book->sections === []) {
            $this->failExport($export);

            return;
        }
        $this->publishBook($export, $book);
    }

    private function publishBook(EpubExport $export, EpubBookModel $book): void
    {
        $sizeBytes = $this->files->saveBook($export, function (string $path) use ($book): void {
            $this->writer->write($book, $path);
        });
        $this->entityManager->wrapInTransaction(function () use ($export, $book, $sizeBytes): void {
            $this->articles->deleteAllForExport($export);
            $export->finish($book->countArticles(), $sizeBytes);
        });
        $this->logger->info('An EPUB export is ready.', [
            'export' => $export->requireId(),
            'articles' => $export->getArticleCount(),
            'bytes' => $sizeBytes,
        ]);
        $this->files->removePreparation($export);
    }

    private function failExport(EpubExport $export): void
    {
        $export->fail();
        $this->entityManager->flush();
        $this->logger->info('An EPUB export failed.', [
            'export' => $export->requireId(),
            'articles' => $export->getArticleCount(),
        ]);
    }
}
