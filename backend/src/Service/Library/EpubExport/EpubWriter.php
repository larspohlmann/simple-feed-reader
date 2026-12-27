<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Library\EpubExport\Model\EpubArticleModel;
use App\Service\Library\EpubExport\Model\EpubBookModel;
use App\Service\Library\EpubExport\Model\EpubImageModel;
use App\Service\Library\EpubExport\Model\EpubSectionModel;
use App\Service\Library\EpubExport\Support\AddressAttribute;
use App\Service\Library\EpubExport\Support\XmlText;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** EPUB 3, plus the contents list of EPUB 2, which older e-readers need. */
final readonly class EpubWriter
{
    public function __construct(
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {
    }

    /** @throws IOException when any part of the book cannot be stored */
    public function write(EpubBookModel $book, string $path): void
    {
        $zip = new \ZipArchive();
        $this->requireStored($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        try {
            $this->addEntries($zip, $book);
        } catch (\Throwable $exception) {
            // An archive that is freed with entries in it is written after all.
            $zip->unchangeAll();
            throw $exception;
        }
        $this->requireStored(@$zip->close());
    }

    private function addEntries(\ZipArchive $zip, EpubBookModel $book): void
    {
        $this->requireStored($zip->addFromString('mimetype', 'application/epub+zip'));
        $this->requireStored($zip->setCompressionName('mimetype', \ZipArchive::CM_STORE));
        foreach ($this->renderTexts($book) as $name => $text) {
            $this->requireStored($zip->addFromString($name, $text));
            $this->requireStored($zip->setCompressionName($name, \ZipArchive::CM_DEFLATE));
        }
        foreach ($book->images as $image) {
            $name = 'OEBPS/' . $image->pathInBook;
            $this->requireStored(@$zip->addFile($image->file, $name));
            $this->requireStored($zip->setCompressionName($name, \ZipArchive::CM_STORE));
        }
    }

    private function requireStored(bool $isStored): void
    {
        if (!$isStored) {
            throw new IOException('The book cannot be written.');
        }
    }

    /** @return iterable<string, string> content by name in the archive */
    private function renderTexts(EpubBookModel $book): iterable
    {
        $sections = $this->buildContents($book);
        $locale = XmlText::clean($book->locale);
        $context = [
            'identifier' => XmlText::clean($book->identifier),
            'title' => XmlText::clean($book->title),
            'locale' => $locale,
            'languages' => $this->collectLanguages($locale, $sections),
            'modified' => $book->modifiedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'sections' => $sections,
            'images' => $book->images,
        ];

        yield 'META-INF/container.xml' => $this->twig->render('epub/container.xml.twig');
        yield 'OEBPS/content.opf' => $this->twig->render('epub/content.opf.twig', $context);
        yield 'OEBPS/nav.xhtml' => $this->twig->render('epub/nav.xhtml.twig', $context);
        yield 'OEBPS/toc.ncx' => $this->twig->render('epub/toc.ncx.twig', $context);
        yield 'OEBPS/style.css' => $this->twig->render('epub/style.css');
        foreach ($sections as $section) {
            foreach ($section['articles'] as $article) {
                yield 'OEBPS/' . $article['file'] => $this->twig->render(
                    'epub/article.xhtml.twig',
                    [...$context, 'article' => $article],
                );
            }
        }
    }

    /**
     * @return list<array{
     *     file: string, title: string, playOrder: string, articles: list<array<string, string>>
     * }>
     */
    private function buildContents(EpubBookModel $book): array
    {
        $long = \IntlDateFormatter::LONG;
        $dateFormatter = new \IntlDateFormatter($book->locale, $long, \IntlDateFormatter::NONE, 'UTC');
        $sections = [];
        $articleNumber = 0;
        foreach ($book->sections as $section) {
            $givenFeedTitle = $this->findFeedTitle($section);
            $feedTitle = $givenFeedTitle
                ?? $this->translator->trans('untitled_feed', domain: 'epub', locale: $book->locale);
            $articles = [];
            foreach ($section->articles as $article) {
                $id = sprintf('article-%03d', ++$articleNumber);
                $language = $article->language->value ?? $book->locale;
                $articles[] = $this->nameUntitledArticle([
                    'id' => $id,
                    'file' => $id . '.xhtml',
                    'playOrder' => (string) $articleNumber,
                    'language' => $language,
                    'titleLanguage' => $language,
                    'feedLanguage' => $givenFeedTitle === null ? $book->locale : $language,
                    ...$this->buildArticle($article, $feedTitle, $dateFormatter),
                ], $book->locale);
            }
            $sections[] = [
                'file' => $articles[0]['file'],
                'title' => $feedTitle,
                'playOrder' => $articles[0]['playOrder'],
                'articles' => $articles,
            ];
        }

        return $sections;
    }

    /**
     * @param list<array{articles: list<array<string, string>>}> $sections
     *
     * @return list<string>
     */
    private function collectLanguages(string $locale, array $sections): array
    {
        $languages = [$locale];
        foreach ($sections as $section) {
            $languages = [...$languages, ...array_column($section['articles'], 'language')];
        }

        return array_values(array_unique($languages));
    }

    private function findFeedTitle(EpubSectionModel $section): ?string
    {
        $title = trim(XmlText::clean($section->feedTitle));

        return $title === '' ? null : $title;
    }

    /**
     * @param array<string, string> $article
     *
     * @return array<string, string>
     */
    private function nameUntitledArticle(array $article, string $locale): array
    {
        if ($article['title'] !== '') {
            return $article;
        }

        $name = $article['author'] !== '' ? $article['author'] : $article['feed'];

        return [...$article, 'title' => $name . ' – ' . $article['date'], 'titleLanguage' => $locale];
    }

    /** @return array<string, string> */
    private function buildArticle(
        EpubArticleModel $article,
        string $feedTitle,
        \IntlDateFormatter $dateFormatter,
    ): array {
        $url = AbsoluteHttpUrl::keepIfAbsolute(XmlText::clean($article->url ?? ''));

        return [
            'title' => trim(XmlText::clean($article->title)),
            'feed' => $feedTitle,
            'author' => trim(XmlText::clean($article->author ?? '')),
            'date' => (string) $dateFormatter->format($article->publishedAt),
            'url' => $url === null ? '' : (AddressAttribute::buildUri($url) ?? ''),
            'note' => $article->note->value ?? '',
            'body' => $article->bodyXhtml,
        ];
    }
}
