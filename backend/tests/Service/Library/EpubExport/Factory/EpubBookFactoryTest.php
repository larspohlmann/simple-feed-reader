<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport\Factory;

use App\Entity\Entry;
use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use App\Entity\Feed;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\EpubExport\EpubBodyConverter;
use App\Service\Library\EpubExport\EpubExportFiles;
use App\Service\Library\EpubExport\Factory\EpubBookFactory;
use App\Service\Library\EpubExport\Model\EpubArticleModel;
use App\Service\Library\EpubExport\Model\EpubBookModel;
use App\Service\Library\EpubExport\Model\EpubChapterModel;
use App\Service\Library\EpubExport\Model\EpubNote;
use App\Service\Library\EpubExport\Model\EpubSectionModel;
use App\Tests\Support\AssignsEntityIds;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EpubBookFactoryTest extends KernelTestCase
{
    use AssignsEntityIds;

    private const string PICTURE = 'https://example.com/a.jpg?w=1&h=2';

    private string $directory;
    private EpubExportFiles $files;
    private EpubBookFactory $bookFactory;
    private EpubExport $export;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/epub-books-' . bin2hex(random_bytes(6));
        $this->files = new EpubExportFiles(new Filesystem(), $this->directory);
        $this->bookFactory = new EpubBookFactory(
            $this->files,
            new EpubBodyConverter(
                self::getContainer()->get(TranslatorInterface::class),
                self::getContainer()->get(EmbedProviders::class),
            ),
            new NaiveUtcClock(new MockClock('2026-12-26 12:00:00', 'Europe/Berlin')),
        );
        $this->export = $this->buildExport(7, 'en');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testTheBookIsNamedAndDatedAfterItsExport(): void
    {
        $book = $this->buildBook([]);

        self::assertSame('Reading list – 2026-12-25', $book->title);
        self::assertSame('en', $book->locale);
        self::assertSame('2026-12-26T11:00:00+00:00', $book->modifiedAt->format(\DateTimeInterface::ATOM));
        self::assertSame([], $book->sections);
        self::assertSame([], $book->images);
    }

    public function testTheIdentifierStaysTheSameForTheSameExport(): void
    {
        $identifier = $this->buildBook([])->identifier;
        $other = $this->bookFactory->buildBook($this->buildExport(8, 'en'), []);

        self::assertSame($identifier, $this->bookFactory->buildBook($this->buildExport(7, 'en'), [])->identifier);
        self::assertNotSame($identifier, $other->identifier);
        self::assertStringStartsWith('urn:uuid:', $identifier);
        self::assertTrue(Uuid::isValid(substr($identifier, \strlen('urn:uuid:'))));
    }

    public function testFeedsSortByTheAccountLanguageWithoutRegardToCaseAndAccents(): void
    {
        $this->export = $this->buildExport(7, 'es');

        $book = $this->buildBook([
            $this->buildChapter(feedTitle: 'Zeta'),
            $this->buildChapter(feedTitle: 'ñandú'),
            $this->buildChapter(feedTitle: 'Nzz'),
            $this->buildChapter(feedTitle: 'alpha'),
            $this->buildChapter(feedTitle: 'Élan'),
            $this->buildChapter(feedTitle: 'Echo'),
            $this->buildChapter(feedTitle: '2600'),
        ]);

        self::assertSame(['2600', 'alpha', 'Echo', 'Élan', 'Nzz', 'ñandú', 'Zeta'], $this->listFeedTitles($book));
    }

    public function testArticlesOfAFeedStandTogetherNewestFirst(): void
    {
        $book = $this->buildBook([
            $this->buildChapter('Zero date', 'Feed', publishedAt: '0000-00-00 00:00:00'),
            $this->buildChapter('Old', 'Feed', publishedAt: '2026-12-01 10:00:00'),
            $this->buildChapter('New', 'Feed', publishedAt: '2026-12-24 10:00:00'),
            $this->buildChapter('Elsewhere', 'Other'),
            $this->buildChapter('As new, picked later', 'Feed', publishedAt: '2026-12-24 10:00:00'),
        ]);

        self::assertSame(['Feed', 'Other'], $this->listFeedTitles($book));
        self::assertSame(
            ['New', 'As new, picked later', 'Old', 'Zero date'],
            array_map(static fn (EpubArticleModel $article): string => $article->title, $book->sections[0]->articles),
        );
    }

    public function testFeedsWithoutAReadableNameShareOneSection(): void
    {
        $book = $this->buildBook([
            $this->buildChapter(feedTitle: ''),
            $this->buildChapter(feedTitle: " \x01"),
        ]);

        self::assertSame([''], $this->listFeedTitles($book));
        self::assertCount(2, $book->sections[0]->articles);
    }

    public function testAnArticleCarriesWhatItsChapterHolds(): void
    {
        $book = $this->buildBook([
            new EpubChapterModel(
                'Title',
                'Feed',
                'Jana Steger',
                new \DateTimeImmutable('2026-12-24 10:00:00'),
                'https://example.com/article',
                EpubNote::Unreadable,
                '<p>a<br>b</p><video src="https://example.com/clip.mp4"></video>',
                FeedLanguage::French,
            ),
        ]);

        $article = $book->sections[0]->articles[0];
        self::assertSame(FeedLanguage::French, $article->language);
        self::assertEquals(new EpubArticleModel(
            'Title',
            'Jana Steger',
            new \DateTimeImmutable('2026-12-24 10:00:00'),
            'https://example.com/article',
            EpubNote::Unreadable,
            '<p>a<br/>b</p><p><a href="https://example.com/clip.mp4">'
            . '<span xml:lang="en" lang="en">Video</span></a></p>',
            FeedLanguage::French,
        ), $article);
    }

    public function testAnArticleWithoutAChapterIsSkipped(): void
    {
        $articles = [$this->pickArticle(0, $this->buildChapter('Kept', 'Feed')), $this->pickArticle(1, null)];

        $book = $this->bookFactory->buildBook($this->export, $articles);

        self::assertSame(['Feed'], $this->listFeedTitles($book));
        self::assertCount(1, $book->sections[0]->articles);
    }

    public function testAnImageInTwoArticlesIsInTheBookOnce(): void
    {
        $this->files->saveImage($this->export, self::PICTURE, 'jpeg');
        $html = '<p><img src="https://example.com/a.jpg?w=1&amp;h=2" alt="A"></p>';

        $book = $this->buildBook([$this->buildChapter(html: $html), $this->buildChapter(html: $html)]);

        $path = 'images/' . sha1(self::PICTURE) . '.jpg';
        self::assertCount(1, $book->images);
        self::assertSame($path, $book->images[0]->pathInBook);
        self::assertStringEqualsFile($book->images[0]->file, 'jpeg');
        foreach ($book->sections[0]->articles as $article) {
            self::assertSame('<p><img src="' . $path . '" alt="A"/></p>', $article->bodyXhtml);
        }
    }

    public function testAnImageMarkedMissingOrNeverLoadedIsNotInTheBook(): void
    {
        $this->files->saveImage($this->export, self::PICTURE, null);
        $html = '<p>Text</p><p><img src="https://example.com/a.jpg?w=1&amp;h=2"></p>'
            . '<p><img src="https://example.com/never.jpg"></p>';

        $book = $this->buildBook([$this->buildChapter(html: $html)]);

        self::assertSame([], $book->images);
        self::assertSame('<p>Text</p>', $book->sections[0]->articles[0]->bodyXhtml);
    }

    /** @param list<EpubChapterModel> $chapters */
    private function buildBook(array $chapters): EpubBookModel
    {
        $articles = [];
        foreach ($chapters as $position => $chapter) {
            $articles[] = $this->pickArticle($position, $chapter);
        }

        return $this->bookFactory->buildBook($this->export, $articles);
    }

    private function pickArticle(int $position, ?EpubChapterModel $chapter): EpubExportArticle
    {
        $date = new \DateTimeImmutable('2026-12-24 10:00:00');
        $feed = new Feed('https://example.com/feed.xml');
        $entry = self::withId(new Entry($feed, 'guid-' . $position, null, '', $date, $date), $position + 1);
        if ($chapter !== null) {
            $this->files->saveChapter($this->export, $entry->requireId(), $chapter);
        }

        return new EpubExportArticle($this->export, $entry, $position);
    }

    private function buildChapter(
        string $title = 'Title',
        string $feedTitle = 'Feed',
        string $html = '<p>Text</p>',
        string $publishedAt = '2026-12-24 10:00:00',
    ): EpubChapterModel {
        $date = new \DateTimeImmutable($publishedAt);

        return new EpubChapterModel($title, $feedTitle, null, $date, null, null, $html, null);
    }

    /** @return list<string> */
    private function listFeedTitles(EpubBookModel $book): array
    {
        return array_map(static fn (EpubSectionModel $section): string => $section->feedTitle, $book->sections);
    }

    private function buildExport(int $exportId, string $locale): EpubExport
    {
        $createdAt = new \DateTimeImmutable('2026-12-25 10:00:00');
        $user = self::withId(new User('book@example.com', $createdAt), 1);
        $user->setLocale($locale);

        return self::withId(new EpubExport($user, 'Reading list', 'reading-list.epub', 1, $createdAt), $exportId);
    }
}
