<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport;

use App\Enum\FeedLanguage;
use App\Service\Library\EpubExport\EpubWriter;
use App\Service\Library\EpubExport\Model\EpubArticleModel;
use App\Service\Library\EpubExport\Model\EpubBookModel;
use App\Service\Library\EpubExport\Model\EpubImageModel;
use App\Service\Library\EpubExport\Model\EpubNote;
use App\Service\Library\EpubExport\Model\EpubSectionModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class EpubWriterTest extends KernelTestCase
{
    private const string IDENTIFIER = 'urn:uuid:0b7e6f0a-52c4-4d0c-9d55-3f1d6a3c2b10';
    private const string PHOTO = 'images/0a4d55a8d778e5022fab701977c5d840bbc486d0.jpg';
    private const array CONTENTS = [
        ['article-001.xhtml', 'Alpha'],
        ['article-001.xhtml', 'First'],
        ['article-002.xhtml', 'Second'],
        ['article-003.xhtml', 'Beta'],
        ['article-003.xhtml', 'Third'],
    ];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/epub-writer-' . bin2hex(random_bytes(8));
        new Filesystem()->dumpFile($this->directory . '/photo.jpg', 'jpeg bytes');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testTheMimetypeComesFirstStoredAndWithoutExtraField(): void
    {
        $this->write($this->buildBook());

        $bytes = (string) file_get_contents($this->directory . '/book.epub');

        self::assertSame('mimetypeapplication/epub+zip', substr($bytes, 30, 28));
        self::assertSame("\x00\x00", substr($bytes, 8, 2));
        self::assertSame("\x00\x00", substr($bytes, 28, 2));
    }

    public function testNoEntryHasACommentAndEveryNameIsReadable(): void
    {
        $names = array_keys($this->write($this->buildBook()));
        $zip = new \ZipArchive();
        $zip->open($this->directory . '/book.epub');

        self::assertCount($zip->numFiles, $names);
        foreach ($names as $name) {
            self::assertMatchesRegularExpression('#^[A-Za-z0-9./-]+$#', $name);
            self::assertSame('', $zip->getCommentName($name), $name);
        }
        $zip->close();
    }

    public function testEveryFileIsInTheManifestAndEveryManifestEntryExists(): void
    {
        $entries = $this->write($this->buildBook());

        $manifest = [];
        foreach ($this->query($entries['OEBPS/content.opf'], '//o:manifest/o:item') as $item) {
            $manifest[] = 'OEBPS/' . $item->getAttribute('href');
        }
        $outside = ['mimetype', 'META-INF/container.xml', 'OEBPS/content.opf'];

        self::assertEqualsCanonicalizing(array_values(array_diff(array_keys($entries), $outside)), $manifest);
        self::assertSame([...$outside], array_values(array_intersect(array_keys($entries), $outside)));
        self::assertSame('jpeg bytes', $entries['OEBPS/' . self::PHOTO]);
    }

    public function testImagesAreStoredAndTextIsDeflated(): void
    {
        $this->write($this->buildBook());
        $zip = new \ZipArchive();
        $zip->open($this->directory . '/book.epub');

        $image = $zip->statName('OEBPS/' . self::PHOTO);
        $article = $zip->statName('OEBPS/article-001.xhtml');
        $zip->close();

        self::assertIsArray($image);
        self::assertIsArray($article);
        self::assertSame(\ZipArchive::CM_STORE, $image['comp_method']);
        self::assertSame(\ZipArchive::CM_DEFLATE, $article['comp_method']);
    }

    public function testAllXmlIsWellFormed(): void
    {
        $entries = $this->write($this->buildBook(
            title: 'Tom & "Jerry" <b>',
            sections: [new EpubSectionModel("a\x0Bb", [
                $this->buildArticle('Tom & "Jerry" <b>', author: "a\x0Bb", url: "https://e.example/?a=1&b=\"\x01"),
                $this->buildArticle("a\x0Bb"),
            ])],
        ));

        foreach ($entries as $name => $content) {
            if (preg_match('/\.(xml|opf|ncx|xhtml)$/', $name) === 1) {
                self::assertTrue(new \DOMDocument()->loadXML($content), $name);
            }
        }
        self::assertSame('Tom & "Jerry" <b>', $this->text($entries['OEBPS/content.opf'], '//dc:title'));
        self::assertSame('Tom & "Jerry" <b>', $this->text($entries['OEBPS/article-001.xhtml'], '//h:h1'));
        self::assertSame('ab', $this->text($entries['OEBPS/article-002.xhtml'], '//h:h1'));
        $meta = $this->text($entries['OEBPS/article-001.xhtml'], '//h:p[@class="meta"]');
        self::assertStringContainsString('ab', $meta);
        $link = $this->query($entries['OEBPS/article-001.xhtml'], '//h:p[@class="original"]/h:a')[0];
        self::assertSame('https://e.example/?a=1&b=%22', $link->getAttribute('href'));
    }

    public function testTheContentsListsFeedsAndTheirArticles(): void
    {
        $entries = $this->write($this->buildBook());

        $navigation = [];
        foreach ($this->query($entries['OEBPS/nav.xhtml'], '//h:nav[@id="toc"]//h:a') as $link) {
            $navigation[] = [$link->getAttribute('href'), $link->textContent];
        }
        $contents = $entries['OEBPS/toc.ncx'];
        $legacy = [];
        $playOrders = [];
        foreach ($this->query($contents, '//n:navPoint') as $point) {
            $path = '//n:navPoint[@id="' . $point->getAttribute('id') . '"]';
            $playOrders[] = $point->getAttribute('playOrder');
            $legacy[] = [
                $this->query($contents, $path . '/n:content')[0]->getAttribute('src'),
                $this->text($contents, $path . '/n:navLabel/n:text'),
            ];
        }

        self::assertSame(self::CONTENTS, $navigation);
        self::assertSame(self::CONTENTS, $legacy);
        self::assertSame(['1', '1', '2', '3', '3'], $playOrders, 'one number per page');
        self::assertCount(2, $this->query($entries['OEBPS/nav.xhtml'], '//h:nav/h:ol/h:li/h:ol'));
        self::assertCount(2, $this->query($entries['OEBPS/toc.ncx'], '//n:navMap/n:navPoint'));
        self::assertSame(
            self::IDENTIFIER,
            $this->query($entries['OEBPS/toc.ncx'], '//n:meta[@name="dtb:uid"]')[0]->getAttribute('content'),
        );
    }

    public function testTheSpineStartsWithTheContentsAndKeepsTheOrder(): void
    {
        $entries = $this->write($this->buildBook());
        $package = $entries['OEBPS/content.opf'];

        $spine = [];
        foreach ($this->query($package, '//o:spine/o:itemref') as $reference) {
            $item = $this->query($package, '//o:item[@id="' . $reference->getAttribute('idref') . '"]')[0];
            $spine[] = $item->getAttribute('href');
        }

        self::assertSame(['nav.xhtml', 'article-001.xhtml', 'article-002.xhtml', 'article-003.xhtml'], $spine);
        self::assertSame('ncx', $this->query($package, '//o:spine')[0]->getAttribute('toc'));
        self::assertSame(self::IDENTIFIER, $this->text($package, '//dc:identifier'));
        self::assertSame('Simple Feed Reader', $this->text($package, '//dc:creator'));
        self::assertSame('2026-12-25T09:30:05Z', $this->text($package, '//o:meta[@property="dcterms:modified"]'));
    }

    public function testTheBookDeclaresItsAccessibility(): void
    {
        $package = $this->write($this->buildBook())['OEBPS/content.opf'];

        self::assertSame(['textual', 'visual'], $this->texts($package, '//o:meta[@property="schema:accessMode"]'));
        self::assertSame('textual,visual', $this->text($package, '//o:meta[@property="schema:accessModeSufficient"]'));
        self::assertSame(
            ['tableOfContents', 'readingOrder', 'structuralNavigation', 'displayTransformability'],
            $this->texts($package, '//o:meta[@property="schema:accessibilityFeature"]'),
        );
        self::assertSame('none', $this->text($package, '//o:meta[@property="schema:accessibilityHazard"]'));
        self::assertSame([], $this->query($package, '//o:meta[@property="dcterms:conformsTo"]'));
    }

    public function testABookWithoutImagesIsReadAsTextAlone(): void
    {
        $publishedAt = new \DateTimeImmutable('2026-12-24');
        $article = new EpubArticleModel('First', null, $publishedAt, null, null, '<p>one</p>', null);
        $package = $this->write($this->buildBook(
            sections: [new EpubSectionModel('Alpha', [$article])],
            images: [],
        ))['OEBPS/content.opf'];

        self::assertSame(['textual'], $this->texts($package, '//o:meta[@property="schema:accessMode"]'));
        self::assertSame('textual', $this->text($package, '//o:meta[@property="schema:accessModeSufficient"]'));
    }

    public function testTheStylesheetSetsNoColour(): void
    {
        $stylesheet = $this->write($this->buildBook())['OEBPS/style.css'];

        self::assertDoesNotMatchRegularExpression('/color|#[0-9a-f]{3}/i', $stylesheet);
    }

    public function testAppleBooksOpensTheBookAtTheContents(): void
    {
        $navigation = $this->write($this->buildBook())['OEBPS/nav.xhtml'];

        $landmarks = $this->query($navigation, '//h:nav[@epub:type="landmarks"]')[0];
        self::assertTrue($landmarks->hasAttribute('hidden'));
        $start = $this->query($navigation, '//h:nav[@epub:type="landmarks"]//h:a')[0];
        self::assertSame('ibooks:reader-start-page', $start->getAttribute('epub:type'));
        self::assertSame('nav.xhtml', $start->getAttribute('href'));
        self::assertStringContainsString(
            'epub:prefix="ibooks: http://vocabulary.itunes.apple.com/rdf/ibooks/vocabulary-extensions-1.0"',
            $navigation,
        );
    }

    public function testTheLanguageAndTheHeadingsFollowTheAccount(): void
    {
        $entries = $this->write($this->buildBook(locale: 'de'));

        self::assertSame('de', $this->text($entries['OEBPS/content.opf'], '//dc:language'));
        foreach (['nav.xhtml', 'article-001.xhtml'] as $page) {
            self::assertStringContainsString('xml:lang="de" lang="de"', $entries['OEBPS/' . $page], $page);
        }
        self::assertSame('Inhalt', $this->text($entries['OEBPS/nav.xhtml'], '//h:h1'));
        $article = $entries['OEBPS/article-001.xhtml'];
        self::assertSame('Originalartikel', $this->text($article, '//h:p[@class="original"]/h:a'));
        self::assertStringContainsString('24. Dezember 2026', $this->text($article, '//h:p[@class="meta"]'));
    }

    public function testAnArticleInAnotherLanguageIsTaggedWithIt(): void
    {
        $entries = $this->write($this->buildBook(locale: 'de', sections: [new EpubSectionModel('Alpha', [
            $this->buildArticle(
                'First',
                url: 'https://e.example/1',
                note: EpubNote::Preview,
                language: FeedLanguage::English,
            ),
            $this->buildArticle('Second', language: FeedLanguage::German),
            $this->buildArticle('Third'),
        ])]));

        $article = $entries['OEBPS/article-001.xhtml'];
        self::assertStringContainsString('xml:lang="en" lang="en">', $article);
        foreach (['//h:p[@class="original"]', '//h:p[@class="note"]', '//h:p[@class="meta"]/h:span'] as $own) {
            $this->assertTagged('de', $article, $own);
        }
        self::assertStringContainsString('24. Dezember 2026', $this->text($article, '//h:p[@class="meta"]/h:span'));

        foreach (['article-002.xhtml', 'article-003.xhtml'] as $page) {
            self::assertSame(1, substr_count($entries['OEBPS/' . $page], ' lang="'), $page);
            self::assertStringContainsString('xml:lang="de" lang="de">', $entries['OEBPS/' . $page], $page);
        }

        $links = $this->query($entries['OEBPS/nav.xhtml'], '//h:nav[@id="toc"]/h:ol/h:li/h:ol/h:li/h:a');
        self::assertSame(['en', '', ''], array_map(
            static fn (\DOMElement $link): string => $link->getAttribute('lang'),
            $links,
        ));
        self::assertSame('en', $links[0]->getAttribute('xml:lang'));
        self::assertSame(['de', 'en'], $this->texts($entries['OEBPS/content.opf'], '//dc:language'));
    }

    public function testAMadeUpTitleIsInTheAccountLanguage(): void
    {
        $entries = $this->write($this->buildBook(locale: 'de', sections: [new EpubSectionModel('Alpha', [
            $this->buildArticle('', author: 'Ada', language: FeedLanguage::English),
        ])]));

        $this->assertFirstArticleNamed($entries, 'Ada – 24. Dezember 2026');
        $link = $this->query($entries['OEBPS/nav.xhtml'], '//h:a[@href="article-001.xhtml"][not(../h:ol)]')[0];
        self::assertFalse($link->hasAttribute('lang'));
        self::assertFalse($link->hasAttribute('xml:lang'));
        foreach (['//h:title', '//h:h1'] as $title) {
            $this->assertTagged('de', $entries['OEBPS/article-001.xhtml'], $title);
        }
    }

    public function testAPublishersTitleIsInTheArticlesLanguage(): void
    {
        $entries = $this->write($this->buildBook(locale: 'de', sections: [new EpubSectionModel('Alpha', [
            $this->buildArticle('First', language: FeedLanguage::English),
        ])]));

        self::assertSame([], $this->query($entries['OEBPS/article-001.xhtml'], '//h:title[@lang] | //h:h1[@lang]'));
    }

    public function testAMadeUpFeedNameIsInTheAccountLanguage(): void
    {
        $entries = $this->write($this->buildBook(locale: 'de', sections: [new EpubSectionModel('', [
            $this->buildArticle('First', author: 'Ada', language: FeedLanguage::English),
            $this->buildArticle('Second', author: 'Ada'),
        ])]));

        $foreign = $entries['OEBPS/article-001.xhtml'];
        $meta = '//h:p[@class="meta"]';
        self::assertSame('Feed ohne Titel · Ada · 24. Dezember 2026', $this->text($foreign, $meta));
        self::assertSame(['Feed ohne Titel', '24. Dezember 2026'], $this->texts($foreign, $meta . '/h:span'));
        $this->assertTagged('de', $foreign, $meta . '/h:span[1]');
        $this->assertTagged('de', $foreign, $meta . '/h:span[2]');

        $own = $entries['OEBPS/article-002.xhtml'];
        self::assertSame('Feed ohne Titel · Ada · 24. Dezember 2026', $this->text($own, $meta));
        self::assertSame([], $this->query($own, '//h:span'));
    }

    public function testAFeedsOwnNameCarriesNoLanguage(): void
    {
        $entries = $this->write($this->buildBook(locale: 'de', sections: [new EpubSectionModel('Alpha & Co', [
            $this->buildArticle('First', language: FeedLanguage::English),
        ])]));

        $article = $entries['OEBPS/article-001.xhtml'];
        self::assertSame('Alpha & Co · 24. Dezember 2026', $this->text($article, '//h:p[@class="meta"]'));
        self::assertSame(['24. Dezember 2026'], $this->texts($article, '//h:p[@class="meta"]/h:span'));
    }

    public function testThePackageListsTheAccountLanguageAndThenEachOtherOnce(): void
    {
        $entries = $this->write($this->buildBook(locale: 'de', sections: [
            new EpubSectionModel('Alpha', [
                $this->buildArticle('First', language: FeedLanguage::French),
                $this->buildArticle('Second', language: FeedLanguage::English),
            ]),
            new EpubSectionModel('Beta', [$this->buildArticle('Third', language: FeedLanguage::French)]),
        ]));

        self::assertSame(['de', 'fr', 'en'], $this->texts($entries['OEBPS/content.opf'], '//dc:language'));
    }

    public function testAnArticleShowsFeedAuthorDateAndOriginal(): void
    {
        $entries = $this->write($this->buildBook());

        $full = $entries['OEBPS/article-001.xhtml'];
        self::assertSame('First', $this->text($full, '//h:h1'));
        self::assertSame('Alpha · Ada · December 24, 2026', $this->text($full, '//h:p[@class="meta"]'));
        self::assertSame('Original article', $this->text($full, '//h:p[@class="original"]/h:a'));
        $link = $this->query($full, '//h:p[@class="original"]/h:a')[0];
        self::assertSame('https://e.example/1', $link->getAttribute('href'));
        self::assertSame('one', $this->text($full, '//h:em'));

        $bare = $entries['OEBPS/article-002.xhtml'];
        self::assertSame('Alpha · December 24, 2026', $this->text($bare, '//h:p[@class="meta"]'));
        self::assertCount(0, $this->query($bare, '//h:a'));
    }

    public function testTheOriginalIsLinkedByAValidUri(): void
    {
        $entries = $this->write($this->buildBook(sections: [
            new EpubSectionModel('Alpha', [$this->buildArticle('First', url: 'https://e.example/a]#b#c')]),
        ]));

        $link = $this->query($entries['OEBPS/article-001.xhtml'], '//h:p[@class="original"]/h:a')[0];
        self::assertSame('https://e.example/a%5D#b%23c', $link->getAttribute('href'));
    }

    #[DataProvider('addressesThatAreNotLinked')]
    public function testOnlyAWebAddressIsLinked(string $address): void
    {
        $entries = $this->write($this->buildBook(
            sections: [new EpubSectionModel('Alpha', [$this->buildArticle('First', url: $address)])],
        ));

        self::assertCount(0, $this->query($entries['OEBPS/article-001.xhtml'], '//h:a'));
    }

    /** @return iterable<string, array{string}> */
    public static function addressesThatAreNotLinked(): iterable
    {
        yield 'script' => ['javascript:alert(1)'];
        yield 'data' => ['data:text/html,x'];
        yield 'relative' => ['/a'];
        yield 'no valid port' => ['http://tel:116123/'];
    }

    #[DataProvider('notes')]
    public function testANoteIsShownAboveTheText(EpubNote $note, string $sentence): void
    {
        $entries = $this->write($this->buildBook(
            sections: [new EpubSectionModel('Alpha', [$this->buildArticle('First', note: $note)])],
        ));
        $article = $entries['OEBPS/article-001.xhtml'];

        self::assertSame($sentence, $this->text($article, '//h:p[@class="note"]'));
        self::assertCount(1, $this->query($article, '//h:p[@class="note"]/following-sibling::h:p[h:em]'));
    }

    /** @return iterable<string, array{EpubNote, string}> */
    public static function notes(): iterable
    {
        yield 'unreadable' => [EpubNote::Unreadable, 'The page could not be read. This is the text from the feed.'];
        yield 'preview' => [EpubNote::Preview, 'This is the free preview of a paywalled article.'];
    }

    #[DataProvider('untitledArticles')]
    public function testAnArticleWithoutATitleIsNamedByAuthorOrFeedAndDate(
        string $title,
        ?string $author,
        string $name,
    ): void {
        $entries = $this->write($this->buildBook(
            sections: [new EpubSectionModel('Alpha', [$this->buildArticle($title, author: $author)])],
        ));

        $this->assertFirstArticleNamed($entries, $name);
    }

    #[DataProvider('unusualDates')]
    public function testAnUnusualDateIsNeverEmpty(\DateTimeImmutable $publishedAt, string $locale, string $date): void
    {
        $article = new EpubArticleModel('', 'Ada', $publishedAt, null, null, '', null);

        $entries = $this->write($this->buildBook(
            locale: $locale,
            sections: [new EpubSectionModel('Alpha', [$article])],
        ));

        $this->assertFirstArticleNamed($entries, 'Ada – ' . $date);
        self::assertSame(
            'Alpha · Ada · ' . $date,
            $this->text($entries['OEBPS/article-001.xhtml'], '//h:p[@class="meta"]'),
        );
    }

    /** @return iterable<string, array{\DateTimeImmutable, string, string}> */
    public static function unusualDates(): iterable
    {
        $zero = new \DateTimeImmutable('0000-00-00 00:00:00+00:00');

        yield 'zero date' => [$zero, 'en', 'December 2, 2'];
        yield 'zero date in German' => [$zero, 'de', '2. Dezember 2'];
        yield 'zero date in French' => [$zero, 'fr', '2 décembre 2'];
        yield 'zero date in Spanish' => [$zero, 'es', '2 de diciembre de 2'];
        yield 'five-digit year' => [$zero->setDate(12026, 1, 2), 'en', 'January 2, 12026'];
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function untitledArticles(): iterable
    {
        yield 'empty, with author' => ['', 'Ada', 'Ada – December 24, 2026'];
        yield 'empty, without author' => ['', null, 'Alpha – December 24, 2026'];
        yield 'control character, with author' => ["\x01", 'Ada', 'Ada – December 24, 2026'];
        yield 'control character, without author' => ["\x01", null, 'Alpha – December 24, 2026'];
        yield 'blanks, blank author' => [" \n ", " \x01 ", 'Alpha – December 24, 2026'];
    }

    #[DataProvider('untitledFeeds')]
    public function testAFeedWithoutATitleIsNamedInTheAccountLanguage(string $locale, string $name): void
    {
        $entries = $this->write($this->buildBook(
            locale: $locale,
            sections: [new EpubSectionModel(" \x01 ", [$this->buildArticle('First')])],
        ));

        self::assertSame($name, $this->text($entries['OEBPS/nav.xhtml'], '//h:nav[@id="toc"]/h:ol/h:li/h:a'));
        self::assertSame($name, $this->text($entries['OEBPS/toc.ncx'], '//n:navMap/n:navPoint/n:navLabel/n:text'));
        self::assertStringStartsWith(
            $name . ' · ',
            $this->text($entries['OEBPS/article-001.xhtml'], '//h:p[@class="meta"]'),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function untitledFeeds(): iterable
    {
        yield 'English' => ['en', 'Untitled feed'];
        yield 'German' => ['de', 'Feed ohne Titel'];
        yield 'French' => ['fr', 'Flux sans titre'];
        yield 'Spanish' => ['es', 'Feed sin título'];
    }

    public function testAMissingImageIsAStorageErrorAndLeavesNoBook(): void
    {
        $this->expectException(IOException::class);

        try {
            $this->write($this->buildBook(images: [new EpubImageModel(self::PHOTO, $this->directory . '/gone.jpg')]));
        } finally {
            self::assertFileDoesNotExist($this->directory . '/book.epub');
        }
    }

    public function testATargetThatCannotBeOpenedIsAStorageError(): void
    {
        $this->expectException(IOException::class);

        $this->buildWriter()->write($this->buildBook(), $this->directory);
    }

    public function testABookThatCannotBeStoredIsAStorageError(): void
    {
        $this->expectException(IOException::class);

        $this->buildWriter()->write($this->buildBook(), $this->directory . '/gone/book.epub');
    }

    private function assertTagged(string $language, string $xml, string $expression): void
    {
        $elements = $this->query($xml, $expression);
        self::assertCount(1, $elements, $expression);
        self::assertSame($language, $elements[0]->getAttribute('lang'), $expression);
        self::assertSame($language, $elements[0]->getAttribute('xml:lang'), $expression);
    }

    /** @param array<string, string> $entries */
    private function assertFirstArticleNamed(array $entries, string $name): void
    {
        $link = '//h:nav/h:ol/h:li/h:ol//h:a[@href="article-001.xhtml"]';
        $label = '//n:navPoint/n:navPoint[n:content/@src="article-001.xhtml"]/n:navLabel/n:text';

        self::assertSame($name, $this->text($entries['OEBPS/nav.xhtml'], $link));
        self::assertSame($name, $this->text($entries['OEBPS/toc.ncx'], $label));
        self::assertSame($name, $this->text($entries['OEBPS/article-001.xhtml'], '//h:title'));
        self::assertSame($name, $this->text($entries['OEBPS/article-001.xhtml'], '//h:h1'));
    }

    /**
     * @param list<EpubSectionModel>|null $sections
     * @param list<EpubImageModel>|null   $images
     */
    private function buildBook(
        string $title = 'Reading list – 2026-12-25',
        string $locale = 'en',
        ?array $sections = null,
        ?array $images = null,
    ): EpubBookModel {
        $photo = new EpubImageModel(self::PHOTO, $this->directory . '/photo.jpg');

        return new EpubBookModel(
            self::IDENTIFIER,
            $title,
            $locale,
            new \DateTimeImmutable('2026-12-25 10:30:05+01:00'),
            $sections ?? [
                new EpubSectionModel('Alpha', [
                    $this->buildArticle('First', author: 'Ada', url: 'https://e.example/1'),
                    $this->buildArticle('Second'),
                ]),
                new EpubSectionModel('Beta', [$this->buildArticle('Third')]),
            ],
            $images ?? [$photo],
        );
    }

    private function buildArticle(
        string $title,
        ?string $author = null,
        ?string $url = null,
        ?EpubNote $note = null,
        ?FeedLanguage $language = null,
    ): EpubArticleModel {
        return new EpubArticleModel(
            $title,
            $author,
            new \DateTimeImmutable('2026-12-24 23:00:00+00:00'),
            $url,
            $note,
            '<p><em>one</em><img src="' . self::PHOTO . '" alt=""/></p>',
            $language,
        );
    }

    private function buildWriter(): EpubWriter
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return new EpubWriter($twig, self::getContainer()->get(TranslatorInterface::class));
    }

    /** @return array<string, string> content by entry name, in archive order */
    private function write(EpubBookModel $book): array
    {
        $this->buildWriter()->write($book, $this->directory . '/book.epub');

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->directory . '/book.epub', \ZipArchive::CHECKCONS));
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $name = (string) $zip->getNameIndex($index);
            self::assertArrayNotHasKey($name, $entries);
            $entries[$name] = (string) $zip->getFromIndex($index);
        }
        $zip->close();

        return $entries;
    }

    /** @return list<\DOMElement> */
    private function query(string $xml, string $expression): array
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml));
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('h', 'http://www.w3.org/1999/xhtml');
        $xpath->registerNamespace('o', 'http://www.idpf.org/2007/opf');
        $xpath->registerNamespace('n', 'http://www.daisy.org/z3986/2005/ncx/');
        $xpath->registerNamespace('dc', 'http://purl.org/dc/elements/1.1/');
        $nodes = $xpath->query($expression);
        self::assertInstanceOf(\DOMNodeList::class, $nodes);

        return array_values(array_filter(
            iterator_to_array($nodes),
            static fn (mixed $node): bool => $node instanceof \DOMElement,
        ));
    }

    /** @return list<string> */
    private function texts(string $xml, string $expression): array
    {
        return array_map(
            static fn (\DOMElement $element): string => trim($element->textContent),
            $this->query($xml, $expression),
        );
    }

    private function text(string $xml, string $expression): string
    {
        $elements = $this->query($xml, $expression);
        self::assertCount(1, $elements, $expression);

        return trim($elements[0]->textContent);
    }
}
