<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport;

use App\Entity\Discussion;
use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryMedium;
use App\Entity\EntryState;
use App\Entity\EntryText;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Entity\QuotedPostContent;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\LinkCardRepository;
use App\Service\Content\ArticleSite\SiteIcon\PageSiteIcon;
use App\Service\Content\Reader\EntryArticleReader;
use App\Service\Content\Reader\ExtractionCoverageGate;
use App\Service\Content\Reader\HeroImageSelector;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\OriginalHeroResolver;
use App\Service\Foundation\Sanitize\ServedHtmlSanitizer;
use App\Service\Library\EpubExport\EpubChapterReader;
use App\Service\Library\EpubExport\EpubFeedTextComposer;
use App\Service\Library\EpubExport\Model\EpubNote;
use App\Tests\DbTestCase;
use App\Tests\Support\FakeArticleExtractor;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\ThreadChains;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EpubChapterReaderTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private const string PAGE = 'https://example.com/article';
    private const string PICTURE = 'https://example.com/picture.jpg';

    private FakeArticleExtractor $extractor;
    private EpubChapterReader $chapters;
    private User $reader;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extractor = new FakeArticleExtractor();
        $this->chapters = new EpubChapterReader(
            new EntryArticleReader($this->extractor, new ExtractionCoverageGate(), new PageSiteIcon()),
            new EpubFeedTextComposer(
                new OriginalHeroResolver(new HeroImageSelector()),
                ThreadChains::repository($this->entityManager),
                self::getContainer()->get(LinkCardRepository::class),
                self::getContainer()->get(TranslatorInterface::class),
                new ServedHtmlSanitizer(),
            ),
        );
        $this->reader = $this->user('epub-chapters@example.com');
        $this->feed = $this->persistFeed('https://example.com/feed.xml');
        $this->subscribe($this->reader, $this->feed)->setCustomTitle('My name for it');
        $this->entityManager->flush();
    }

    public function testAPageThatCanBeReadGivesItsTextWithoutANote(): void
    {
        $entry = $this->persistArticle();
        $entry->getImage()->storePending(self::PICTURE, 800, 450);
        $entry->setMedia([new EntryMedium('https://example.com/second.jpg', 'image')], []);
        $this->pageHolds('<p>From the page</p>');
        $this->feed->recordTraits($this->feed->getTraits()->withLanguage(FeedLanguage::German));

        $chapter = $this->chapters->read($this->findRow($entry), 'en');

        self::assertSame('<p>From the page</p>', $chapter->html);
        self::assertNull($chapter->note);
        self::assertSame('Article', $chapter->title);
        self::assertSame('My name for it', $chapter->feedTitle);
        self::assertSame('Jana Steger', $chapter->author);
        self::assertSame(self::PAGE, $chapter->url);
        self::assertEquals(new \DateTimeImmutable('2026-12-24 10:00:00'), $chapter->publishedAt);
        self::assertSame([self::PAGE], $this->extractor->calls);
        self::assertSame(FeedLanguage::German, $chapter->language);
    }

    public function testAPaywalledPageGivesItsPreviewWithANote(): void
    {
        $this->extractor->willReturn(
            ExtractionResultModel::ok(self::PAGE, 'Page title', null, null, '<p>Preview</p>', null, paywalled: true),
        );

        $chapter = $this->chapters->read($this->findRow($this->persistArticle()), 'en');

        self::assertSame('<p>Preview</p>', $chapter->html);
        self::assertSame(EpubNote::Preview, $chapter->note);
    }

    #[DataProvider('failures')]
    public function testAFailedPageGivesTheFeedsText(ExtractionFailure $failure, ?EpubNote $note): void
    {
        $this->extractor->willReturn(ExtractionResultModel::failed(self::PAGE, $failure));

        $chapter = $this->chapters->read($this->findRow($this->persistArticle()), 'en');

        self::assertSame('<p>From the feed</p>', $chapter->html);
        self::assertSame($note, $chapter->note);
    }

    /** @return iterable<string, array{ExtractionFailure, ?EpubNote}> */
    public static function failures(): iterable
    {
        foreach (ExtractionFailure::cases() as $failure) {
            yield $failure->value => [$failure, match ($failure) {
                ExtractionFailure::Fetch,
                ExtractionFailure::Unextractable,
                ExtractionFailure::Empty,
                ExtractionFailure::Mismatch => EpubNote::Unreadable,
                ExtractionFailure::NoUrl,
                ExtractionFailure::FeedBodyIsPost,
                ExtractionFailure::PlayerPage => null,
            }];
        }
    }

    public function testTheFeedsTextIsReadWithoutFetching(): void
    {
        $chapter = $this->chapters->readFeedText($this->findRow($this->persistArticle()), 'en');

        self::assertSame('<p>From the feed</p>', $chapter->html);
        self::assertSame(EpubNote::Unreadable, $chapter->note);
        self::assertSame([], $this->extractor->calls);
    }

    public function testAPostHasNoNoteAsItHasNoPageToRead(): void
    {
        $row = $this->findRow($this->persistPost());

        self::assertNull($this->chapters->readFeedText($row, 'en')->note);
        self::assertNull($this->chapters->read($row, 'en')->note);
        self::assertSame([], $this->extractor->calls);
    }

    public function testAnArticlesOwnPictureStartsTheFeedsTextAndItsMediaStaysOut(): void
    {
        $entry = $this->persistArticle();
        $entry->getImage()->storePending(self::PICTURE, 800, 450);
        $entry->setMedia([
            new EntryMedium('https://example.com/chosen-against.jpg', 'image'),
            new EntryMedium(self::PICTURE, 'image'),
        ], []);

        $this->assertFeedText('<p><img src="' . self::PICTURE . '" alt=""></p><p>From the feed</p>', $entry);
    }

    public function testAPostStartsWithItsPictureAndEndsWithItsMedia(): void
    {
        $entry = $this->persistPost();
        $entry->getImage()->storePending(self::PICTURE, 800, 450);
        $entry->setMedia([
            new EntryMedium(self::PICTURE, 'image'),
            new EntryMedium('https://example.com/b.jpg?w=1&h=2', 'image', alt: 'A "quoted" <alt>'),
            new EntryMedium('https://example.com/clip.mp4', 'video'),
            new EntryMedium('javascript:alert(1)', 'video'),
        ], []);

        $this->assertFeedText(
            '<p><img src="https://example.com/picture.jpg" alt=""></p><p>First</p>'
            . '<p><img src="https://example.com/b.jpg?w=1&amp;h=2" alt="A &quot;quoted&quot; &lt;alt&gt;"></p>'
            . '<p><video src="https://example.com/clip.mp4"></video></p>',
            $entry,
        );
    }

    public function testAMediumAlreadyInTheTextIsNotAddedAgain(): void
    {
        $html = '<p>Text</p><img src="https://example.com/b.jpg?w=1&amp;h=2" alt="">'
            . '<video><source src="https://example.com/clip.mp4"></video>';
        $entry = $this->persistPost($html);
        $entry->setMedia([
            new EntryMedium('https://example.com/b.jpg?w=1&h=2', 'image'),
            new EntryMedium('https://example.com/clip.mp4', 'video'),
        ], []);

        $this->assertFeedText($html, $entry);
    }

    public function testASummaryStandsInAsPlainTextForAMissingBody(): void
    {
        $entry = $this->persistArticle();
        $entry->recordText(new EntryText("One <b> & two\nThree"));

        $this->assertFeedText("<p>One &lt;b&gt; &amp; two<br>\nThree</p>", $entry);
    }

    public function testAnEntryWithoutAnyTextGivesAnEmptyChapter(): void
    {
        $entry = $this->persistArticle();
        $entry->recordText(new EntryText());

        $this->assertFeedText('', $entry);
    }

    public function testAThreadIsWholeAndInOrder(): void
    {
        $post = $this->persistPost();
        $post->setMedia([new EntryMedium('https://example.com/1.jpg', 'image')], []);
        $second = $this->persistFollowUp($post, 'Second', '2026-12-24 10:01:00');
        $second->setMedia([new EntryMedium('https://example.com/2.jpg', 'image')], []);
        $this->persistFollowUp($second, 'Third', '2026-12-24 10:02:00');

        $this->assertFeedText(
            '<p>First</p><p><img src="https://example.com/1.jpg" alt=""></p>'
            . '<hr><p>Second</p><p><img src="https://example.com/2.jpg" alt=""></p>'
            . '<hr><p>Third</p>',
            $post,
        );
    }

    public function testAQuotedPostIsAQuotationBeforeTheThreadGoesOn(): void
    {
        $post = $this->persistPost();
        $post->shareQuotedPost($this->buildQuote(), null);
        $this->persistFollowUp($post, 'Second', '2026-12-24 10:01:00');

        $this->assertFeedText(
            "<p>First</p><blockquote><p>Ada &amp; Co</p><p>1 &lt; 2<br>\nNext line</p>"
            . '<p><img src="https://example.com/quoted.jpg" alt="Chart"></p>'
            . '<p><a href="https://social.example/@ada/1?a=1&amp;b=2" rel="noopener noreferrer" target="_blank">'
            . 'Quoted post</a></p></blockquote><hr><p>Second</p>',
            $post,
        );
    }

    public function testASharedLinkFollowsTheMediaByItsTitle(): void
    {
        $post = $this->persistPost();
        $post->setMedia([new EntryMedium('https://example.com/1.jpg', 'image')], []);
        $this->persistLinkCard($post, 0, 'https://news.example/a?b=1&c=2', 'Cats & <dogs>');
        $this->persistLinkCard($post, 1, 'https://news.example/untitled', '');

        $this->assertFeedText(
            '<p>First</p><p><img src="https://example.com/1.jpg" alt=""></p>'
            . $this->buildLinkParagraph('https://news.example/a?b=1&amp;c=2', 'Cats &amp; &lt;dogs&gt;')
            . $this->buildLinkParagraph('https://news.example/untitled', 'https://news.example/untitled'),
            $post,
        );
    }

    public function testASharedLinkTheTextHoldsAlreadyIsNotRepeated(): void
    {
        $post = $this->persistPost('<p>Read <a href="https://news.example/a?b=1&amp;c=2">this</a></p>');
        $this->persistLinkCard($post, 0, 'https://news.example/a?b=1&c=2', 'The title');

        $html = $this->chapters->readFeedText($this->findRow($post), 'en')->html;

        self::assertSame(1, substr_count($html, '<a '));
        self::assertStringNotContainsString('The title', $html);
    }

    public function testAFollowUpPostHasItsOwnSharedLink(): void
    {
        $post = $this->persistPost();
        $second = $this->persistFollowUp($post, 'Second', '2026-12-24 10:01:00');
        $this->persistLinkCard($second, 0, 'https://news.example/second', 'In the thread');
        $this->persistFollowUp($second, 'Third', '2026-12-24 10:02:00');

        $this->assertFeedText(
            '<p>First</p><hr><p>Second</p>'
            . $this->buildLinkParagraph('https://news.example/second', 'In the thread')
            . '<hr><p>Third</p>',
            $post,
        );
    }

    public function testAQuotedPostKeepsItsSharedLinkInTheQuotation(): void
    {
        $post = $this->persistPost();
        $card = new LinkCardContent('https://news.example/quoted', 'In the quotation', null, null, 'News');
        $post->shareQuotedPost($this->buildQuote(), SharedLinks::of($this->entityManager, $card));

        $this->assertFeedText(
            "<p>First</p><blockquote><p>Ada &amp; Co</p><p>1 &lt; 2<br>\nNext line</p>"
            . '<p><img src="https://example.com/quoted.jpg" alt="Chart"></p>'
            . $this->buildLinkParagraph('https://news.example/quoted', 'In the quotation')
            . $this->buildLinkParagraph('https://social.example/@ada/1?a=1&amp;b=2', 'Quoted post')
            . '</blockquote>',
            $post,
        );
    }

    #[DataProvider('quotedPostWords')]
    public function testTheQuotationsLinkIsInTheAccountLanguage(string $locale, string $words): void
    {
        $post = $this->persistPost();
        $post->shareQuotedPost($this->buildQuote(), null);

        $html = $this->chapters->readFeedText($this->findRow($post), $locale)->html;

        self::assertStringContainsString('>' . $words . '</a>', $html);
    }

    /** @return iterable<string, array{string, string}> */
    public static function quotedPostWords(): iterable
    {
        yield 'German' => ['de', 'Zitierter Beitrag'];
        yield 'French' => ['fr', 'Publication citée'];
        yield 'Spanish' => ['es', 'Publicación citada'];
    }

    public function testTheQuotationsLinkCarriesItsLanguageInAPostInAnotherOne(): void
    {
        $post = $this->persistPost();
        $post->recordText(new EntryText(null, '<p>First</p>', FeedLanguage::English));
        $post->shareQuotedPost($this->buildQuote(), null);

        $html = $this->chapters->readFeedText($this->findRow($post), 'de')->html;

        self::assertMatchesRegularExpression('~<p lang="de"><a [^>]+>Zitierter Beitrag</a></p></blockquote>~', $html);
        self::assertSame(1, substr_count($html, 'lang='));
    }

    public function testTheQuotationsLinkCarriesItsLanguageInAPageThatFailedToLoad(): void
    {
        $this->feed->recordTraits($this->feed->getTraits()->withLanguage(FeedLanguage::English));
        $this->extractor->willReturn(ExtractionResultModel::failed(self::PAGE, ExtractionFailure::Fetch));
        $entry = $this->persistArticle();
        $entry->shareQuotedPost($this->buildQuote(), null);

        self::assertStringContainsString('<p lang="de">', $this->chapters->read($this->findRow($entry), 'de')->html);
    }

    #[DataProvider('languagesWithoutADifference')]
    public function testTheQuotationsLinkCarriesNoLanguageWithoutADifference(?FeedLanguage $language): void
    {
        $post = $this->persistPost();
        $post->recordText(new EntryText(null, '<p>First</p>', $language));
        $post->shareQuotedPost($this->buildQuote(), null);

        $html = $this->chapters->readFeedText($this->findRow($post), 'de')->html;

        self::assertStringContainsString('Zitierter Beitrag', $html);
        self::assertStringNotContainsString('lang=', $html);
    }

    /** @return iterable<string, array{?FeedLanguage}> */
    public static function languagesWithoutADifference(): iterable
    {
        yield 'the same' => [FeedLanguage::German];
        yield 'unknown' => [null];
    }

    public function testStylesAndScriptsDoNotReachTheChapter(): void
    {
        $post = $this->persistPost();
        $post->recordText(new EntryText(null, '<style>p { color: red }</style><p>First</p>'));
        $this->persistFollowUp($post, 'Second<script>alert(1)</script>', '2026-12-24 10:01:00');

        $this->assertFeedText('<p>First</p><hr><p>Second</p>', $post);
    }

    #[DataProvider('discussionAddresses')]
    public function testAThreadWithoutAnAddressLinksItsDiscussion(string $discussionUrl, ?string $expected): void
    {
        $entry = $this->persistPost();
        $entry->setDiscussion(Discussion::platformThread($discussionUrl));

        self::assertSame($expected, $this->chapters->readFeedText($this->findRow($entry), 'en')->url);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function discussionAddresses(): iterable
    {
        yield 'a web page' => ['https://forum.example/t/1', 'https://forum.example/t/1'];
        yield 'anything else' => ['javascript:alert(1)', null];
    }

    public function testAnEmptyAddressCountsAsNone(): void
    {
        $entry = $this->persistArticle(url: '');
        $entry->setDiscussion(Discussion::platformThread('https://forum.example/t/1'));

        $chapter = $this->chapters->readFeedText($this->findRow($entry), 'en');

        self::assertSame('https://forum.example/t/1', $chapter->url);
    }

    public function testNothingIsMarkedAsRead(): void
    {
        $marked = $this->persistArticle();
        $unmarked = $this->persistArticle();
        $this->persistState($this->reader, $marked);
        $this->pageHolds('<p>From the page</p>');

        foreach ([$marked, $unmarked] as $entry) {
            $this->chapters->read($this->findRow($entry), 'en');
            $this->chapters->readFeedText($this->findRow($entry), 'en');
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        $states = $this->entityManager->getRepository(EntryState::class)->findAll();
        self::assertCount(1, $states);
        self::assertSame($marked->requireId(), $states[0]->getEntry()->requireId());
        self::assertFalse($states[0]->isHidden());
        self::assertFalse($states[0]->isViewed());
    }

    public function testAChapterTakesItsFeedsLanguage(): void
    {
        $this->feed->recordTraits($this->feed->getTraits()->withLanguage(FeedLanguage::German));
        $entry = $this->persistArticle();

        self::assertSame(FeedLanguage::German, $this->chapters->readFeedText($this->findRow($entry), 'en')->language);
    }

    public function testAPostsOwnLanguageComesBeforeItsFeeds(): void
    {
        $this->feed->recordTraits($this->feed->getTraits()->withLanguage(FeedLanguage::German));
        $post = $this->persistPost();
        $post->recordText(new EntryText(null, '<p>First</p>', FeedLanguage::English));

        self::assertSame(FeedLanguage::English, $this->chapters->readFeedText($this->findRow($post), 'de')->language);
    }

    public function testAChapterWithoutAKnownLanguageNamesNone(): void
    {
        self::assertNull($this->chapters->readFeedText($this->findRow($this->persistArticle()), 'en')->language);
    }

    private function assertFeedText(string $expected, Entry $entry): void
    {
        $html = $this->chapters->readFeedText($this->findRow($entry), 'en')->html;

        self::assertSame($this->normalizeHtml($expected), $this->normalizeHtml($html));
    }

    private function normalizeHtml(string $html): string
    {
        return $html === '' ? '' : (string) HTMLDocument::createFromString(
            '<!DOCTYPE html><body>' . $html,
            \LIBXML_NOERROR,
            'UTF-8',
        )->body?->innerHTML;
    }

    private function pageHolds(string $html): void
    {
        $this->extractor->willReturn(ExtractionResultModel::ok(self::PAGE, 'Page title', null, null, $html, null));
    }

    private function buildQuote(): QuotedPostContent
    {
        return new QuotedPostContent(
            'https://social.example/@ada/1?a=1&b=2',
            'Ada & Co',
            'ada@social.example',
            null,
            null,
            "1 < 2\nNext line",
            [new EntryMedium('https://example.com/quoted.jpg', 'image', alt: 'Chart')],
            null,
        );
    }

    private function persistArticle(string $html = '<p>From the feed</p>', string $url = self::PAGE): Entry
    {
        $published = new \DateTimeImmutable('2026-12-24 10:00:00');
        $entry = new Entry($this->feed, uniqid('guid-', true), $url, 'Article', $published, $published);
        $entry->setAuthor(new EntryAuthor('Jana Steger'));
        $entry->recordText(new EntryText(null, $html));
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function persistPost(string $html = '<p>First</p>'): Entry
    {
        $post = $this->persistEntry($this->feed, 'Post');
        $post->setHeadline(Headline::derived('Post'));
        $post->recordText(new EntryText(null, $html));

        return $post;
    }

    private function persistFollowUp(Entry $parent, string $text, string $publishedAt): Entry
    {
        $followUp = $this->persistEntry($this->feed, 'Follow-up');
        $followUp->setPublishedAt(new \DateTimeImmutable($publishedAt));
        $followUp->recordText(new EntryText(null, '<p>' . $text . '</p>'));
        $followUp->setParent($parent);

        return $followUp;
    }

    private function persistLinkCard(Entry $entry, int $position, string $url, string $title): void
    {
        $preview = new LinkCardContent($url, $title, null, null, 'News');
        $link = SharedLinks::of($this->entityManager, $preview);
        $this->entityManager->persist(new LinkCard($entry, $position, $link));
    }

    private function buildLinkParagraph(string $escapedUrl, string $escapedText): string
    {
        return '<p><a href="' . $escapedUrl . '" rel="noopener noreferrer" target="_blank">'
            . $escapedText . '</a></p>';
    }

    private function findRow(Entry $entry): EntryListRow
    {
        $this->entityManager->flush();

        return self::getContainer()->get(EntryListRepository::class)
            ->getRowForUser($this->reader->requireId(), $entry->requireId());
    }
}
