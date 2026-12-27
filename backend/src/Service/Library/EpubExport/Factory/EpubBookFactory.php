<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Factory;

use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\EpubExport\EpubBodyConverter;
use App\Service\Library\EpubExport\EpubExportFiles;
use App\Service\Library\EpubExport\Model\EpubArticleModel;
use App\Service\Library\EpubExport\Model\EpubBookModel;
use App\Service\Library\EpubExport\Model\EpubChapterModel;
use App\Service\Library\EpubExport\Model\EpubImageModel;
use App\Service\Library\EpubExport\Model\EpubSectionModel;
use App\Service\Library\EpubExport\Support\XmlText;
use Symfony\Component\Uid\Uuid;

final readonly class EpubBookFactory
{
    private const string IDENTIFIER_NAMESPACE = '5f0c1f0e-6f5b-4c56-9a53-2b8d6f1e7c04';

    public function __construct(
        private EpubExportFiles $files,
        private EpubBodyConverter $bodyConverter,
        private NaiveUtcClock $clock,
    ) {
    }

    /** @param list<EpubExportArticle> $articles one without a prepared chapter is left out */
    public function buildBook(EpubExport $export, array $articles): EpubBookModel
    {
        $chapters = $this->findChapters($export, $articles);
        $images = $this->findImages($export, $chapters);
        $locale = $export->getUser()->getLocale();

        return new EpubBookModel(
            $this->buildIdentifier($export),
            $export->getName() . ' – ' . $export->getCreatedAt()->format('Y-m-d'),
            $locale,
            $this->clock->now(),
            $this->buildSections($chapters, $images, $locale),
            array_values($images),
        );
    }

    /**
     * @param list<EpubExportArticle> $articles
     *
     * @return list<EpubChapterModel>
     */
    private function findChapters(EpubExport $export, array $articles): array
    {
        $chapters = [];
        foreach ($articles as $article) {
            $chapter = $this->files->findChapter($export, $article->getEntry()->requireId());
            if ($chapter !== null) {
                $chapters[] = $chapter;
            }
        }

        return $chapters;
    }

    /**
     * @param list<EpubChapterModel> $chapters
     *
     * @return array<string, EpubImageModel> by address
     */
    private function findImages(EpubExport $export, array $chapters): array
    {
        $images = [];
        foreach ($chapters as $chapter) {
            foreach ($this->bodyConverter->findImageUrls($chapter->html) as $address) {
                $file = $this->files->findImage($export, $address);
                if ($file !== null) {
                    $images[$address] = new EpubImageModel('images/' . basename($file), $file);
                }
            }
        }

        return $images;
    }

    /** The same for each build of an export, so an e-reader replaces a book instead of listing it twice. */
    private function buildIdentifier(EpubExport $export): string
    {
        $name = $export->requireId() . ' ' . $export->getCreatedAt()->format('Y-m-d H:i:s');

        return 'urn:uuid:' . Uuid::v5(Uuid::fromString(self::IDENTIFIER_NAMESPACE), $name)->toRfc4122();
    }

    /**
     * @param list<EpubChapterModel>        $chapters
     * @param array<string, EpubImageModel> $images
     *
     * @return list<EpubSectionModel>
     */
    private function buildSections(array $chapters, array $images, string $locale): array
    {
        $imagePaths = array_map(static fn (EpubImageModel $image): string => $image->pathInBook, $images);
        $sections = [];
        foreach ($this->groupByFeed($chapters, $locale) as $feedTitle => $feedChapters) {
            $sections[] = new EpubSectionModel((string) $feedTitle, array_map(
                fn (EpubChapterModel $chapter): EpubArticleModel => $this->buildArticle($chapter, $imagePaths, $locale),
                $feedChapters,
            ));
        }

        return $sections;
    }

    /**
     * @param list<EpubChapterModel> $chapters
     *
     * @return array<array-key, list<EpubChapterModel>> by feed title, which PHP turns into an int when it is a number
     */
    private function groupByFeed(array $chapters, string $locale): array
    {
        usort($chapters, static fn (EpubChapterModel $left, EpubChapterModel $right): int
            => $right->publishedAt <=> $left->publishedAt);
        $byFeed = [];
        foreach ($chapters as $chapter) {
            $byFeed[trim(XmlText::clean($chapter->feedTitle))][] = $chapter;
        }
        $collator = new \Collator($locale);
        uksort($byFeed, static fn (int|string $left, int|string $right): int
            => (int) $collator->compare((string) $left, (string) $right));

        return $byFeed;
    }

    /** @param array<string, string> $imagePaths */
    private function buildArticle(EpubChapterModel $chapter, array $imagePaths, string $locale): EpubArticleModel
    {
        return new EpubArticleModel(
            $chapter->title,
            $chapter->author,
            $chapter->publishedAt,
            $chapter->url,
            $chapter->note,
            $this->bodyConverter->convert($chapter->html, $imagePaths, $locale),
            $chapter->language,
        );
    }
}
