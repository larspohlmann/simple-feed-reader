<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use App\Repository\EntryListRow;
use App\Service\Library\EpubExport\Exception\UnreadableEpubChapterException;
use App\Service\Library\EpubExport\Model\EpubChapterModel;
use Doctrine\ORM\EntityManagerInterface;

/** Prepares one article part by part: its chapter, then each image. A part is a file, so a later run skips it. */
final readonly class EpubArticlePreparation
{
    public function __construct(
        private EpubChapterReader $chapterReader,
        private EpubBodyConverter $bodyConverter,
        private EpubImageLoader $imageLoader,
        private EpubExportFiles $files,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** The start is stored before the work, so a killed process leaves it behind. */
    public function prepareNextPart(EpubExport $export, EpubExportArticle $article, EntryListRow $row): void
    {
        $export->markPreparing();
        $article->recordStart();
        $this->entityManager->flush();

        $chapter = $this->files->findChapter($export, $row->entry->requireId());
        if ($chapter === null) {
            $this->saveChapter($export, $article, $row);
        } else {
            $this->saveNextImage($export, $article, $chapter);
        }

        $article->resetStarts();
        $this->entityManager->flush();
    }

    /** @throws UnreadableEpubChapterException when the next step would find no chapter and read the page again */
    private function saveChapter(EpubExport $export, EpubExportArticle $article, EntryListRow $row): void
    {
        $entryId = $row->entry->requireId();
        $locale = $export->getUser()->getLocale();
        $chapter = $this->isLastStart($article)
            ? $this->chapterReader->readFeedText($row, $locale)
            : $this->chapterReader->read($row, $locale);
        $this->files->saveChapter($export, $entryId, $chapter);
        if ($this->files->findChapter($export, $entryId) === null) {
            throw new UnreadableEpubChapterException($entryId);
        }
    }

    private function saveNextImage(EpubExport $export, EpubExportArticle $article, EpubChapterModel $chapter): void
    {
        $imageUrl = array_find(
            $this->bodyConverter->findImageUrls($chapter->html),
            fn (string $imageUrl): bool => !$this->files->hasImage($export, $imageUrl),
        );
        if ($imageUrl === null) {
            $article->markPrepared();

            return;
        }

        $jpegBytes = $this->isLastStart($article) ? null : $this->imageLoader->load($imageUrl);
        $this->files->saveImage($export, $imageUrl, $jpegBytes);
    }

    private function isLastStart(EpubExportArticle $article): bool
    {
        return $article->getStarts() >= EpubExport::MAX_STARTS;
    }
}
