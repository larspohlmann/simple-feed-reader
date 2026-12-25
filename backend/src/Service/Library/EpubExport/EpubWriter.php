<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Library\EpubExport\Model\EpubArticleModel;
use App\Service\Library\EpubExport\Model\EpubBookModel;
use App\Service\Library\EpubExport\Model\EpubImageModel;
use App\Service\Library\EpubExport\Model\EpubSectionModel;
use App\Service\Library\EpubExport\Support\XmlText;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/** Writes a finished book as EPUB 3 with the EPUB 2 contents list; templates/epub/ owns the markup. */
final readonly class EpubWriter
{
    // ZipStream adds an extra field to every name it flags as UTF-8, which `mimetype` must not have.
    // A comment that is not UTF-8 stops the flag.
    private const string UNFLAGGING_COMMENT = "\xFF";

    public function __construct(
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {
    }

    public function write(EpubBookModel $book, string $path): void
    {
        $stream = fopen($path, 'wb');
        if ($stream === false) {
            throw new IOException('The book cannot be written.', path: $path);
        }
        try {
            $this->writeArchive($book, $stream);
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream */
    private function writeArchive(EpubBookModel $book, $stream): void
    {
        $zip = new ZipStream(
            outputStream: $stream,
            enableZip64: false,
            defaultEnableZeroHeader: false,
            sendHttpHeaders: false,
        );
        $zip->addFile(
            fileName: 'mimetype',
            data: 'application/epub+zip',
            comment: self::UNFLAGGING_COMMENT,
            compressionMethod: CompressionMethod::STORE,
        );
        $images = $this->selectDistinctImages($book);
        foreach ($this->renderTexts($book, $images) as $name => $text) {
            $zip->addFile(fileName: $name, data: $text);
        }
        foreach ($images as $image) {
            $zip->addFileFromPath(
                fileName: 'OEBPS/' . $image->pathInBook,
                path: $image->file,
                compressionMethod: CompressionMethod::STORE,
            );
        }
        $zip->finish();
    }

    /** @return list<EpubImageModel> */
    private function selectDistinctImages(EpubBookModel $book): array
    {
        $images = [];
        foreach ($book->images as $image) {
            $images[$image->pathInBook] = $image;
        }

        return array_values($images);
    }

    /**
     * @param list<EpubImageModel> $images
     *
     * @return iterable<string, string> content by name in the archive
     */
    private function renderTexts(EpubBookModel $book, array $images): iterable
    {
        $sections = $this->buildContents($book);
        $context = [
            'identifier' => XmlText::clean($book->identifier),
            'title' => XmlText::clean($book->title),
            'locale' => XmlText::clean($book->locale),
            'modified' => $book->modifiedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'sections' => $sections,
            'images' => $images,
        ];

        yield 'META-INF/container.xml' => $this->twig->render('epub/container.xml.twig');
        yield 'OEBPS/content.opf' => $this->twig->render('epub/content.opf.twig', $context);
        yield 'OEBPS/nav.xhtml' => $this->twig->render('epub/nav.xhtml.twig', $context);
        yield 'OEBPS/toc.ncx' => $this->twig->render('epub/toc.ncx.twig', $context);
        yield 'OEBPS/style.css' => $this->twig->render('epub/style.css');
        foreach ($sections as $section) {
            yield 'OEBPS/' . $section['file'] => $this->twig->render(
                'epub/section.xhtml.twig',
                [...$context, 'section' => $section],
            );
            foreach ($section['articles'] as $article) {
                yield 'OEBPS/' . $article['file'] => $this->twig->render(
                    'epub/article.xhtml.twig',
                    [...$context, 'article' => $article],
                );
            }
        }
    }

    /**
     * The files and reading order shared by the manifest, both contents lists and the pages.
     *
     * @return list<array{
     *     id: string, file: string, title: string, playOrder: int, articles: list<array<string, string>>
     * }>
     */
    private function buildContents(EpubBookModel $book): array
    {
        $long = \IntlDateFormatter::LONG;
        $dateFormatter = new \IntlDateFormatter($book->locale, $long, \IntlDateFormatter::NONE, 'UTC');
        $sections = [];
        $articleNumber = 0;
        $playOrder = 0;
        foreach ($book->sections as $index => $section) {
            $feedTitle = $this->buildFeedTitle($section, $book->locale);
            $sectionOrder = ++$playOrder;
            $articles = [];
            foreach ($section->articles as $article) {
                $id = sprintf('article-%03d', ++$articleNumber);
                $articles[] = [
                    'id' => $id,
                    'file' => $id . '.xhtml',
                    'playOrder' => (string) ++$playOrder,
                    ...$this->buildArticle($article, $feedTitle, $dateFormatter),
                ];
            }
            $id = sprintf('section-%02d', $index + 1);
            $sections[] = [
                'id' => $id,
                'file' => $id . '.xhtml',
                'title' => $feedTitle,
                'playOrder' => $sectionOrder,
                'articles' => $articles,
            ];
        }

        return $sections;
    }

    private function buildFeedTitle(EpubSectionModel $section, string $locale): string
    {
        $title = trim(XmlText::clean($section->feedTitle));

        return $title !== '' ? $title : $this->translator->trans('untitled_feed', domain: 'epub', locale: $locale);
    }

    /** @return array<string, string> */
    private function buildArticle(
        EpubArticleModel $article,
        string $feedTitle,
        \IntlDateFormatter $dateFormatter,
    ): array {
        $title = trim(XmlText::clean($article->title));
        $author = trim(XmlText::clean($article->author ?? ''));
        $date = (string) $dateFormatter->format($article->publishedAt);
        $url = XmlText::clean($article->url ?? '');

        return [
            'title' => $title !== '' ? $title : ($author !== '' ? $author : $feedTitle) . ' – ' . $date,
            'feed' => $feedTitle,
            'author' => $author,
            'date' => $date,
            'url' => AbsoluteHttpUrl::matches($url) ? $url : '',
            'note' => $article->note->value ?? '',
            'body' => $article->bodyXhtml,
        ];
    }
}
