<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Entity\EpubExportArticle;
use App\Repository\EntryListRow;
use App\Service\Library\EpubExport\Exception\UnreadableEpubChapterException;
use App\Service\Library\EpubExport\Model\EpubChapterModel;

/** Prepares one article part by part: its chapter, then each image. A part is a file, so a later run skips it. */
final readonly class EpubArticlePreparation
{
    public function __construct(
        private EpubChapterReader $chapterReader,
        private EpubBodyConverter $bodyConverter,
        private EpubImageLoader $imageLoader,
        private EpubExportFiles $files,
    ) {
    }

    public function prepareNextPart(EpubExportArticle $article, EntryListRow $row): void
    {
        $chapter = $this->files->findChapter($article->getExport(), $row->entry->requireId());
        if ($chapter === null) {
            $this->saveChapter($article, $row);
        } else {
            $this->saveNextImage($article, $chapter);
        }
    }

    /** @throws UnreadableEpubChapterException when the next step would find no chapter and read the page again */
    private function saveChapter(EpubExportArticle $article, EntryListRow $row): void
    {
        $export = $article->getExport();
        $entryId = $row->entry->requireId();
        $locale = $export->getUser()->getLocale();
        $chapter = $article->hasReachedMaxStarts()
            ? $this->chapterReader->readFeedText($row, $locale)
            : $this->chapterReader->read($row, $locale);
        $this->files->saveChapter($export, $entryId, $chapter);
        if ($this->files->findChapter($export, $entryId) === null) {
            throw new UnreadableEpubChapterException($entryId);
        }
    }

    private function saveNextImage(EpubExportArticle $article, EpubChapterModel $chapter): void
    {
        $export = $article->getExport();
        $imageUrl = array_find(
            $this->bodyConverter->findImageUrls($chapter->html),
            fn (string $imageUrl): bool => !$this->files->hasImage($export, $imageUrl),
        );
        if ($imageUrl === null) {
            $article->markPrepared();

            return;
        }

        $jpegBytes = $article->hasReachedMaxStarts() ? null : $this->imageLoader->load($imageUrl);
        $this->files->saveImage($export, $imageUrl, $jpegBytes);
    }
}
