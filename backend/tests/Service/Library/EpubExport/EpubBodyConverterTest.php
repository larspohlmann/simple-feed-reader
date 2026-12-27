<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport;

use App\Enum\FeedLanguage;
use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Content\Reader\Media\MediaMarkup;
use App\Service\Content\Reader\Media\Model\EmbedTargetModel;
use App\Service\Library\EpubExport\EpubBodyConverter;
use App\Service\Library\EpubExport\Model\EpubChapterModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EpubBodyConverterTest extends KernelTestCase
{
    private const string PHOTO = 'https://i.example/a.jpg?w=1&h=2';
    private const string WATCH = 'https://www.youtube.com/watch?v=M1j_uRqKMKI';
    private const string POSTER = 'https://i.ytimg.com/vi/M1j_uRqKMKI/hqdefault.jpg';

    public function testAnEmptyBodyStaysEmpty(): void
    {
        self::assertSame('', $this->convert(''));
        self::assertSame([], $this->converter()->findImageUrls(''));
    }

    public function testVoidElementsAndEntitiesBecomeValidXml(): void
    {
        self::assertSame(
            "<p>a<br/>b\u{A0}c &amp; d</p><hr/>",
            $this->convert('<p>a<br>b&nbsp;c & d</p><hr>'),
        );
    }

    #[DataProvider('brokenInput')]
    public function testAnyInputComesOutWellFormed(string $html): void
    {
        self::assertNotSame('', $this->convert($html));
    }

    /** @return iterable<string, array{string}> */
    public static function brokenInput(): iterable
    {
        yield 'unclosed and misnested' => ['<p><b><i>a</b></i><table><div>b<tr><td>c'];
        yield 'odd names' => ['<a:b x:y="1" xmlns:z="u" <q="2">t</a:b><p xml:lang="de" foo<="1">u'];
        yield 'foreign content' => ['<svg><a xlink:href="x">s</a><![CDATA[<c>]]></svg><math><mi>m</math>'];
        yield 'comments' => ['<!-- a -- b --><?pi x?><!DOCTYPE html>t'];
        yield 'references to forbidden characters' => ['<p title="&#11;&#xFFFE;&#xD800;">&#1;&#xFFFF;x]]&gt;</p>'];
    }

    public function testControlCharactersAreDropped(): void
    {
        self::assertSame('<p title="de">abc</p>', $this->convert("<p title=\"d\x01e\">a\x0Bb\x00c</p>"));
        self::assertSame('<p title="fg">de</p>', $this->convert('<p title="f&#11;g">d&#12;&#xFFFF;e</p>'));
        self::assertSame('<p>a?b</p>', $this->convert("<p>a\xC3b</p>"));
    }

    public function testUnknownElementsAreReplacedByTheirChildren(): void
    {
        self::assertSame('x', $this->convert('<center><font color="red">x</font></center>'));
        self::assertSame('<h2>a</h2><h3>b</h3>', $this->convert('<h1>a</h1><h3>b</h3>'));
    }

    public function testOnlyTheKeptAttributesSurvive(): void
    {
        self::assertSame(
            '<p xml:lang="ar" lang="ar" dir="rtl" title="t">a</p><ol start="3"><li>b</li></ol>'
            . '<table><tbody><tr><td colspan="2" rowspan="3">c</td></tr></tbody></table>',
            $this->convert(
                '<p xml:lang="fr" lang="ar" dir="rtl" title="t" class="x" id="y" style="z">a</p>'
                . '<ol start="3" type="a"><li>b</li></ol>'
                . '<table width="1"><tr><td colspan="2" rowspan="3" start="1">c</td></tr></table>',
            ),
        );
    }

    public function testAnImageWithAPathGetsIt(): void
    {
        self::assertSame(
            '<p><img src="images/1.jpg" alt="A" title="T"/></p>',
            $this->convert(
                '<p><img src="https://i.example/a.jpg?w=1&amp;h=2" alt="A" title="T" width="3" loading="lazy"'
                . ' data-srcset="x 1w"></p>',
                [self::PHOTO => 'images/1.jpg'],
            ),
        );
    }

    public function testAnImageWithoutADescriptionHasAnEmptyOne(): void
    {
        self::assertSame(
            '<p><img src="images/1.jpg" alt=""/></p>',
            $this->convert('<p><img src="' . self::PHOTO . '"></p>', [self::PHOTO => 'images/1.jpg']),
        );
    }

    public function testAPosterWithoutADescriptionLeavesTheLinkItsWord(): void
    {
        $xhtml = $this->convert(
            '<a href="' . self::WATCH . '"><img src="' . self::POSTER . '"></a>',
            [self::POSTER => 'images/2.jpg'],
        );

        self::assertStringContainsString('<img src="images/2.jpg" alt=""/><br/>Video</a>', $xhtml);
    }

    public function testAHeaderCellKeepsAKnownScope(): void
    {
        self::assertSame(
            '<table><tbody><tr><th scope="col">a</th><th scope="row">b</th><th title="t">c</th><td>d</td>'
            . '<th scope="rowgroup">e</th><th scope="colgroup">f</th></tr></tbody></table>',
            $this->convert(
                '<table><tr><th scope="COL">a</th><th scope=" row ">b</th><th scope="banana" title="t">c</th>'
                . '<td scope="row">d</td><th scope="rowgroup">e</th><th scope="colgroup">f</th></tr></table>',
            ),
        );
    }

    public function testAHeaderCellThatIsRenamedLosesItsScope(): void
    {
        self::assertSame(
            '<h3>' . str_repeat('<span class="line">', 4) . 'a' . str_repeat('</span>', 4) . '</h3>',
            $this->convert('<h3><table><tr><th scope="col">a</th></tr></table></h3>'),
        );
    }

    #[DataProvider('emptiedByADroppedImage')]
    public function testWhatAnImageLeavesEmptyGoesWithIt(string $html, string $expected): void
    {
        self::assertSame($expected, $this->convert($html));
    }

    /** @return iterable<string, array{string, string}> */
    public static function emptiedByADroppedImage(): iterable
    {
        $image = '<img src="https://i.example/gone.jpg">';

        yield 'figure' => ['<figure>' . $image . '</figure>', ''];
        yield 'nested holders' => [
            '<div><figure><a href="https://e.example">' . $image . '&nbsp;</a>'
            . '<figcaption> </figcaption></figure></div>',
            '',
        ];
        yield 'two images' => ['<p><span>' . $image . '</span>' . $image . '</p>', ''];
        yield 'a caption stays' => [
            '<figure>' . $image . '<figcaption>Cap</figcaption></figure>',
            '<figure><figcaption>Cap</figcaption></figure>',
        ];
        yield 'text stays' => ['<p>a' . $image . '</p>', '<p>a</p>'];
        yield 'a cell stays' => [
            '<table><tbody><tr><td>' . $image . '</td></tr></tbody></table>',
            '<table><tbody><tr><td/></tr></tbody></table>',
        ];
        yield 'empty without an image stays' => ['<p></p>', '<p/>'];
    }

    public function testAHolderWithAnotherImageStays(): void
    {
        self::assertSame(
            '<figure><img src="images/1.jpg" alt=""/></figure>',
            $this->convert(
                '<figure><img src="' . self::PHOTO . '"><img src="/relative.jpg"></figure>',
                [self::PHOTO => 'images/1.jpg'],
            ),
        );
    }

    public function testImageAddressesAreListedOnceAndOnlyWhenTheyCanBeLoaded(): void
    {
        $html = '<img src="https://i.example/a.jpg?w=1&amp;h=2"><img src="data:image/png;base64,AA==">'
            . '<img src="/b.jpg"><img src=""><img><p><img src="HTTP://i.example/c.svg"></p>'
            . '<img src=" https://i.example/a.jpg?w=1&amp;h=2 ">'
            . '<video src="https://v.example/a.mp4"><img src="https://i.example/fallback.jpg"></video>';

        self::assertSame([self::PHOTO, 'HTTP://i.example/c.svg'], $this->converter()->findImageUrls($html));
    }

    #[DataProvider('links')]
    public function testLinksKeepOnlyWebAndMailAddresses(string $href, string $expected): void
    {
        self::assertSame($expected, $this->convert('<a href="' . $href . '" target="_blank" rel="x">go</a>'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function links(): iterable
    {
        yield 'https' => ['https://e.example/', '<a href="https://e.example/">go</a>'];
        yield 'http' => ['HTTP://e.example/', '<a href="HTTP://e.example/">go</a>'];
        yield 'mailto' => ['MailTo:a@e.example', '<a href="MailTo:a@e.example">go</a>'];
        yield 'javascript' => ['javascript:alert(1)', '<a>go</a>'];
        yield 'relative' => ['/a', '<a>go</a>'];
        yield 'fragment' => ['#note', '<a>go</a>'];
        yield 'characters no URI holds' => [
            'https://e.example/a]#b#c',
            '<a href="https://e.example/a%5D#b%23c">go</a>',
        ];
        yield 'no valid port' => ['http://tel:116123/', '<a>go</a>'];
    }

    #[DataProvider('media')]
    public function testVideoAndAudioBecomeALink(string $html, string $expected): void
    {
        self::assertSame($expected, $this->convert($html));
    }

    /** @return iterable<string, array{string, string}> */
    public static function media(): iterable
    {
        yield 'own address' => [
            '<video src="https://v.example/a.mp4" controls><source src="https://v.example/b.mp4">no</video>',
            '<p><a href="https://v.example/a.mp4">Video</a></p>',
        ];
        yield 'first web source' => [
            '<video src="/a.mp4"><source src="blob:x"><source src="https://v.example/b.mp4">'
            . '<source src="https://v.example/c.mp4"></video>',
            '<p><a href="https://v.example/b.mp4">Video</a></p>',
        ];
        yield 'audio' => [
            '<audio><source src="https://v.example/a.mp3"></audio>',
            '<p><a href="https://v.example/a.mp3">Audio</a></p>',
        ];
        yield 'already in a paragraph' => [
            '<p><video src="https://v.example/a.mp4"></video></p>',
            '<p><a href="https://v.example/a.mp4">Video</a></p>',
        ];
        yield 'characters no URI holds' => [
            '<video src="https://v.example/[a].mp4"></video>',
            '<p><a href="https://v.example/%5Ba%5D.mp4">Video</a></p>',
        ];
        yield 'first valid address' => [
            '<video src="http://tel:116123/"><source src="https://v.example/b.mp4"></video>',
            '<p><a href="https://v.example/b.mp4">Video</a></p>',
        ];
        yield 'no address' => ['<video><source src="/a.mp4">fallback</video><audio></audio>', ''];
    }

    #[DataProvider('mediaWords')]
    public function testTheMediaWordIsInTheGivenLanguage(string $locale, string $video, string $audio): void
    {
        $xhtml = $this->converter()->convert(
            $this->buildChapter('<video src="https://v.example/a"></video><audio src="https://v.example/b"></audio>'),
            [],
            $locale,
        );

        self::assertSame(
            '<p><a href="https://v.example/a">' . $video . '</a></p>'
            . '<p><a href="https://v.example/b">' . $audio . '</a></p>',
            $xhtml,
        );
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function mediaWords(): iterable
    {
        yield 'en' => ['en', 'Video', 'Audio'];
        yield 'de' => ['de', 'Video', 'Audio'];
        yield 'fr' => ['fr', 'Vidéo', 'Audio'];
        yield 'es' => ['es', 'Vídeo', 'Audio'];
    }

    public function testTheMediaWordCarriesItsLanguageInAnArticleInAnotherOne(): void
    {
        $embed = '<p><a href="' . self::WATCH . '"><img src="images/1.jpg" alt="Watch on YouTube"/><br/>'
            . '<span xml:lang="fr" lang="fr">Vidéo</span></a></p>';

        self::assertSame(
            '<p><a href="https://v.example/a"><span xml:lang="fr" lang="fr">Vidéo</span></a></p>'
            . '<p>b<span class="line"><a href="https://v.example/b"><span xml:lang="fr" lang="fr">Audio</span></a>'
            . '</span></p>' . $embed . $embed,
            $this->convertMediaForAFrenchAccount(FeedLanguage::English),
        );
    }

    public function testTheMediaWordCarriesNoLanguageInAnArticleInTheAccountLanguage(): void
    {
        $embed = '<p><a href="' . self::WATCH . '"><img src="images/1.jpg" alt="Watch on YouTube"/><br/>Vidéo</a></p>';

        self::assertSame(
            '<p><a href="https://v.example/a">Vidéo</a></p>'
            . '<p>b<span class="line"><a href="https://v.example/b">Audio</a></span></p>' . $embed . $embed,
            $this->convertMediaForAFrenchAccount(FeedLanguage::French),
        );
    }

    public function testAnEmbeddedVideoLinksItsPageBelowItsPoster(): void
    {
        self::assertSame(
            '<p><a href="' . self::WATCH . '"><img src="images/1.jpg" alt="Watch on YouTube"/><br/>Video</a></p>'
            . '<p>After</p>',
            $this->convert(
                $this->buildEmbed('https://youtu.be/M1j_uRqKMKI') . '<p>After</p>',
                [self::POSTER => 'images/1.jpg'],
            ),
        );
    }

    public function testAnEmbeddedVideoKeepsItsLinkWithoutThePoster(): void
    {
        self::assertSame(
            '<p><a href="' . self::WATCH . '">Video</a></p>',
            $this->convert($this->buildEmbed('https://www.youtube.com/shorts/M1j_uRqKMKI')),
        );
    }

    #[DataProvider('otherEmbeds')]
    public function testAnyOtherEmbedKeepsItsAddressAndIsNamedByItsKind(string $url, string $expected): void
    {
        self::assertSame($expected, $this->convert($this->buildEmbed($url)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function otherEmbeds(): iterable
    {
        yield 'video' => [
            'https://vimeo.com/1226652197/abc123',
            '<p><a href="https://player.vimeo.com/video/1226652197?h=abc123">Video</a></p>',
        ];
        yield 'audio' => [
            'https://open.spotify.com/episode/27uRYdAHvcKADidfnR8BN4',
            '<p><a href="https://open.spotify.com/embed/episode/27uRYdAHvcKADidfnR8BN4">Audio</a></p>',
        ];
    }

    public function testAnotherProvidersPosterStaysAboveItsLink(): void
    {
        $url = 'https://player.vimeo.com/video/1226652197';

        self::assertSame(
            '<p><a href="' . $url . '"><img src="images/1.jpg" alt="Watch on Vimeo"/><br/>Video</a></p>',
            $this->convert($this->buildEmbed($url, self::PHOTO), [self::PHOTO => 'images/1.jpg']),
        );
    }

    public function testAnEmbedInsideAParagraphStaysInIt(): void
    {
        self::assertSame(
            '<p>Before <a href="' . self::WATCH . '">Video</a> after</p>',
            $this->convert('<p>Before ' . $this->buildEmbed(self::WATCH) . ' after</p>'),
        );
    }

    public function testALinkWithItsOwnTextKeepsItAndOpensNoPlayer(): void
    {
        self::assertSame(
            '<p><a href="' . self::WATCH . '&amp;t=90">the talk</a> and <a href="' . self::WATCH . '">its end</a></p>',
            $this->convert(
                '<p><a href="' . self::WATCH . '&amp;t=90">the talk</a>'
                . ' and <a href="https://www.youtube.com/embed/M1j_uRqKMKI?rel=0">its end</a></p>',
            ),
        );
    }

    #[DataProvider('captions')]
    public function testACaptionKeepsItsElementOnlyAtTheEdgeOfItsFigure(string $html, string $expected): void
    {
        self::assertSame($expected, $this->convert($html, [self::PHOTO => 'images/1.jpg']));
    }

    /** @return iterable<string, array{string, string}> */
    public static function captions(): iterable
    {
        $image = '<img src="' . self::PHOTO . '">';
        $kept = '<img src="images/1.jpg" alt=""/>';

        yield 'last' => [
            '<figure>' . $image . "<figcaption>C</figcaption>\n</figure>",
            '<figure>' . $kept . '<figcaption>C</figcaption></figure>',
        ];
        yield 'first' => [
            "<figure>\n<figcaption>C</figcaption>" . $image . '</figure>',
            '<figure><figcaption>C</figcaption>' . $kept . '</figure>',
        ];
        yield 'between' => [
            '<figure><a>' . $image . '</a><figcaption>C</figcaption><div>MCD, 2026</div></figure>',
            '<figure><a>' . $kept . '</a><div class="caption">C</div><div>MCD, 2026</div></figure>',
        ];
        yield 'between text and an element' => [
            '<figure>t<figcaption>C</figcaption><p>p</p></figure>',
            '<figure>t<div class="caption">C</div><p>p</p></figure>',
        ];
        yield 'first once a dropped image is gone' => [
            '<figure><p><img src="/gone.jpg"></p><figcaption>C</figcaption><p>p</p></figure>',
            '<figure><figcaption>C</figcaption><p>p</p></figure>',
        ];
        yield 'two' => [
            '<figure><figcaption>C</figcaption>' . $image . '<figcaption>D</figcaption></figure>',
            '<figure><figcaption>C</figcaption>' . $kept . '<div class="caption">D</div></figure>',
        ];
        yield 'deeper in the figure' => [
            '<figure><div>' . $image . '<figcaption lang="en">C</figcaption></div></figure>',
            '<figure><div>' . $kept . '<div xml:lang="en" lang="en" class="caption">C</div></div></figure>',
        ];
        yield 'in an inline element that goes' => [
            '<figure><span><p>a</p><figcaption>C</figcaption>d</span></figure>',
            '<figure><p>a</p><div class="caption">C</div>d</figure>',
        ];
        yield 'after text in several parts' => [
            '<figure><font>t</font> <font> </font><figcaption>C</figcaption><p>p</p></figure>',
            '<figure>t  <div class="caption">C</div><p>p</p></figure>',
        ];
        yield 'first after a no-break space' => [
            '<figure>&nbsp;<figcaption>C</figcaption>' . $image . '</figure>',
            '<figure><figcaption>C</figcaption>' . $kept . '</figure>',
        ];
        yield 'last before a no-break space' => [
            '<figure>' . $image . '<figcaption>C</figcaption>&nbsp;&emsp;</figure>',
            '<figure>' . $kept . '<figcaption>C</figcaption></figure>',
        ];
        yield 'first after white space in several parts' => [
            '<figure>&nbsp;<font> </font><figcaption>C</figcaption>' . $image . '</figure>',
            '<figure><figcaption>C</figcaption>' . $kept . '</figure>',
        ];
        yield 'after words with a no-break space between' => [
            '<figure><b>a</b>&nbsp;<i>b</i><figcaption>C</figcaption></figure>',
            "<figure><b>a</b>\u{A0}<i>b</i><figcaption>C</figcaption></figure>",
        ];
        yield 'without a figure' => [
            '<div><figcaption><p>C</p></figcaption></div>',
            '<div><div class="caption"><p>C</p></div></div>',
        ];
    }

    #[DataProvider('lists')]
    public function testAListHoldsNothingButItsItems(string $html, string $expected): void
    {
        self::assertSame($expected, $this->convert($html, [self::PHOTO => 'images/1.jpg']));
    }

    /** @return iterable<string, array{string, string}> */
    public static function lists(): iterable
    {
        yield 'blocks' => [
            "<ul><p>a</p>\n<li>b</li><div>c</div><div>d</div></ul>",
            "<ul><li><p>a</p>\n</li><li>b</li><li><div>c</div></li><li><div>d</div></li></ul>",
        ];
        yield 'text up to the next block or item' => [
            '<ol start="2">a <b>b</b> c<p>d</p>e<li>f</li></ol>',
            '<ol start="2"><li>a <b>b</b> c</li><li><p>d</p>e</li><li>f</li></ol>',
        ];
        yield 'an image' => [
            '<ul><img src="' . self::PHOTO . '"></ul>',
            '<ul><li><img src="images/1.jpg" alt=""/></li></ul>',
        ];
        yield 'nothing to read' => [
            "<ul><p></p>\n<li>a</li><p>&nbsp;</p><br><p><img src=\"/gone.jpg\"></p></ul>",
            '<ul>  <li>a</li>  </ul>',
        ];
        yield 'no-break spaces beside items' => [
            '<ul>&nbsp;<li>a</li>&emsp;<li>b</li></ul>',
            '<ul> <li>a</li> <li>b</li></ul>',
        ];
        yield 'no-break spaces beside items in a wrapper' => [
            '<ol><div>&nbsp;<li>a</li></div></ol>',
            '<ol> <li>a</li></ol>',
        ];
        yield 'no-break spaces beside terms' => [
            '<dl>&nbsp;<dt>a</dt>&nbsp;<dd>b</dd>&emsp;</dl>',
            '<dl> <dt>a</dt> <dd>b</dd> </dl>',
        ];
        yield 'a list after an item' => [
            '<ol><li>a</li> <ol><li>b</li></ol><li>c</li></ol>',
            '<ol><li>a<ol><li>b</li></ol></li> <li>c</li></ol>',
        ];
        yield 'a list after a stray block' => [
            '<ul><p>a</p><p></p><ul><li>b</li></ul></ul>',
            '<ul><li><p>a</p><ul><li>b</li></ul></li> </ul>',
        ];
        yield 'a list before any item' => [
            '<ul><ul><li>a</li></ul><li>b</li></ul>',
            '<ul><li><ul><li>a</li></ul></li><li>b</li></ul>',
        ];
        yield 'definitions after an item' => [
            '<ul><li>a</li><dl><dt>b</dt><dd>c</dd></dl></ul>',
            '<ul><li>a<dl><dt>b</dt><dd>c</dd></dl></li></ul>',
        ];
        yield 'items in a wrapper' => [
            '<ul><div><li>a</li> <li>b</li></div><li>c</li></ul>',
            '<ul><li>a</li> <li>b</li><li>c</li></ul>',
        ];
        yield 'terms in a wrapper' => [
            '<dl><div><dt>a</dt><dd>b</dd></div><div><dt>c</dt><dt>d</dt><dd>e</dd></div></dl>',
            '<dl><dt>a</dt><dd>b</dd><dt>c</dt><dt>d</dt><dd>e</dd></dl>',
        ];
        yield 'empty paragraphs around terms' => [
            '<dl><p></p><dt>a</dt><dd>b</dd><p> <br></p><dt>c</dt><dd></dd></dl>',
            '<dl> <dt>a</dt><dd>b</dd> <dt>c</dt><dd/></dl>',
        ];
        yield 'items without a list' => [
            '<div><li>a</li></div><dt>b</dt><dd>c</dd>',
            '<div><div>a</div></div><div>b</div><div>c</div>',
        ];
        yield 'an item in the wrong list' => ['<ul><dd>a</dd></ul>', '<ul><li><div>a</div></li></ul>'];
        yield 'a definition without a term' => ['<dl><dd>a</dd></dl>', '<div><div>a</div></div>'];
        yield 'a term without a definition' => [
            '<dl><dt>a</dt><dd>b</dd><dt>c</dt></dl>',
            '<div><div>a</div><div>b</div><div>c</div></div>',
        ];
        yield 'text among definitions' => [
            '<dl><dt>a</dt>b<dd>c</dd></dl>',
            '<div><div>a</div>b<div>c</div></div>',
        ];
        yield 'no definitions at all' => ['<dl></dl>', '<dl/>'];
    }

    #[DataProvider('blocksInALine')]
    public function testABlockStandsOnlyWhereABlockMay(string $html, string $expected): void
    {
        self::assertSame($expected, $this->convert($html));
    }

    /** @return iterable<string, array{string, string}> */
    public static function blocksInALine(): iterable
    {
        yield 'in a span' => ['<div><span lang="en">a<p>b</p></span></div>', '<div>a<p>b</p></div>'];
        yield 'below several inline elements' => [
            '<b>a<i><u>b</u><div>c</div></i></b><b>d</b>',
            'a<u>b</u><div>c</div><b>d</b>',
        ];
        yield 'in a list' => ['<ul><span><p>a</p></span></ul>', '<ul><li><p>a</p></li></ul>'];
        yield 'in a link' => [
            '<div><a href="https://e.example/"><div>a</div></a></div>',
            '<div><a href="https://e.example/"><div>a</div></a></div>',
        ];
        yield 'in a link in a span' => [
            '<span><a href="https://e.example/"><div>a</div></a></span>',
            '<a href="https://e.example/"><div>a</div></a>',
        ];
        yield 'in a heading' => [
            '<h2><b><div>a</div></b><p>b</p></h2>',
            '<h2><b><span class="line">a</span></b><span class="line">b</span></h2>',
        ];
        yield 'in preformatted text' => [
            '<pre><div>a</div><div>b</div></pre>',
            '<pre><span class="line">a</span><span class="line">b</span></pre>',
        ];
        yield 'a list in a heading' => [
            '<h3><ol start="3"><li>a</li></ol></h3>',
            '<h3><span class="line"><span class="line">a</span></span></h3>',
        ];
        yield 'a table in a heading' => [
            '<h3><table><tr><td colspan="2" rowspan="3">a</td></tr></table></h3>',
            '<h3>' . str_repeat('<span class="line">', 4) . 'a' . str_repeat('</span>', 4) . '</h3>',
        ];
        yield 'a video in a span' => [
            '<span>a<video src="https://v.example/a.mp4"></video></span>',
            '<span>a<span class="line"><a href="https://v.example/a.mp4">Video</a></span></span>',
        ];
        yield 'a video between words of a paragraph' => [
            '<p>a<video src="https://v.example/a.mp4"></video>b</p>',
            '<p>a<span class="line"><a href="https://v.example/a.mp4">Video</a></span>b</p>',
        ];
        yield 'a video alone in a dropped element of a paragraph' => [
            '<p>a<font><video src="https://v.example/a"></video></font>b</p>',
            '<p>a<span class="line"><a href="https://v.example/a">Video</a></span>b</p>',
        ];
        yield 'two media in a span' => [
            '<span><video src="https://v.example/a"></video><audio src="https://v.example/b"></audio></span>',
            '<span><span class="line"><a href="https://v.example/a">Video</a></span>'
            . '<span class="line"><a href="https://v.example/b">Audio</a></span></span>',
        ];
        yield 'a table in a paragraph' => [
            'a <p lang="en">b<table><tr><td>c</td></tr></table>d</p>e',
            'a <div xml:lang="en" lang="en">b<table><tbody><tr><td>c</td></tr></tbody></table>d</div>e',
        ];
        yield 'a table in a line of a paragraph' => [
            '<p>a<span>b<table><tr><td>c</td></tr></table></span></p>d',
            '<div>ab<table><tbody><tr><td>c</td></tr></tbody></table></div>d',
        ];
        yield 'a rule' => ['<span>a<hr>b</span>', 'a<hr/>b'];
        yield 'a figure' => [
            '<span>a<figure><figcaption>b</figcaption></figure></span>',
            'a<figure><figcaption>b</figcaption></figure>',
        ];
        yield 'a quotation' => ['<span>a<blockquote>b</blockquote></span>', 'a<blockquote>b</blockquote>'];
        yield 'in a quotation' => ['<blockquote><p>a</p></blockquote>', '<blockquote><p>a</p></blockquote>'];
        yield 'in the caption of a table' => [
            '<table><caption><p>a</p></caption><tr><td>b</td></tr></table>',
            '<table><caption><p>a</p></caption><tbody><tr><td>b</td></tr></tbody></table>',
        ];
        yield 'in cells, terms and a caption' => [
            '<table><tr><th><p>a</p></th><td><p>b</p></td></tr></table><dl><dt><p>c</p></dt><dd><p>d</p></dd></dl>'
            . '<figure><figcaption><p>e</p></figcaption></figure>',
            '<table><tbody><tr><th><p>a</p></th><td><p>b</p></td></tr></tbody></table>'
            . '<dl><dt><p>c</p></dt><dd><p>d</p></dd></dl><figure><figcaption><p>e</p></figcaption></figure>',
        ];
        yield 'a table in preformatted text' => [
            '<pre lang="en"><b><table><tr><td><pre>1</pre></td><td><pre>a  b</pre></td></tr></table></b></pre>',
            '<div xml:lang="en" lang="en" class="pre"><table><tbody><tr><td><pre>1</pre></td><td><pre>a  b</pre></td>'
            . '</tr></tbody></table></div>',
        ];
    }

    public function testALinkHoldsNoOtherLink(): void
    {
        self::assertSame(
            '<a href="https://e.example/"><span class="line">Video</span>a</a>',
            $this->convert('<a href="https://e.example/"><video src="https://v.example/a.mp4"></video>a</a>'),
        );
    }

    public function testALinkHoldsNoOtherLinkBelowADroppedElement(): void
    {
        self::assertSame(
            '<a href="https://e.example/">a<b>b</b></a>',
            $this->convert(
                '<a href="https://e.example/">a<object><b><a href="https://e.example/b">b</a></b></object></a>',
            ),
        );
    }

    public function testAnEmbedInACaptionGetsItsOwnParagraph(): void
    {
        self::assertSame(
            '<figure><figcaption><p><a href="' . self::WATCH . '">Video</a></p></figcaption></figure>',
            $this->convert('<figure><figcaption>' . $this->buildEmbed(self::WATCH) . '</figcaption></figure>'),
        );
    }

    #[DataProvider('deepNesting')]
    public function testTheDepthLimitCutsNoElementFromItsParts(string $html, string $wholes): void
    {
        $xhtml = $this->convert($html . 'deep');

        self::assertStringContainsString('deep', $xhtml);
        self::assertDoesNotMatchRegularExpression('/<(' . $wholes . ')>[^<]/', $xhtml);
    }

    /** @return iterable<string, array{string, string}> */
    public static function deepNesting(): iterable
    {
        yield 'lists alone' => [str_repeat('<ul>', 5000), 'ul'];
        yield 'definitions' => [str_repeat('<dl><dt>a</dt><dd>', 5000), 'dl'];
        foreach (['', '<div>', '<div><div>', '<div><div><div>'] as $shift => $opening) {
            yield 'lists shifted by ' . $shift => [$opening . str_repeat('<ul><li>', 5000), 'ul'];
            yield 'tables shifted by ' . $shift => [
                $opening . str_repeat('<table><tr><td>', 5000),
                'table|tbody|tr',
            ];
        }
    }

    public function testDeepNestingIsFlattenedToWhatAReaderCanOpen(): void
    {
        $xhtml = $this->convert(str_repeat('<div><blockquote>', 15000) . 'deep<br>end');

        self::assertStringContainsString('deep<br/>end', $xhtml);
        self::assertSame(100, substr_count($xhtml, '<div>') + substr_count($xhtml, '<blockquote>'));
    }

    /** @param array<string, string> $imagePaths */
    private function convert(string $html, array $imagePaths = []): string
    {
        $xhtml = $this->converter()->convert($this->buildChapter($html), $imagePaths, 'en');
        \Dom\XMLDocument::createFromString('<body xmlns="http://www.w3.org/1999/xhtml">' . $xhtml . '</body>');

        return $xhtml;
    }

    private function buildChapter(string $html, ?FeedLanguage $language = null): EpubChapterModel
    {
        return new EpubChapterModel(
            'Title',
            'Feed',
            null,
            new \DateTimeImmutable('2026-12-24'),
            null,
            null,
            $html,
            $language,
        );
    }

    private function convertMediaForAFrenchAccount(FeedLanguage $articleLanguage): string
    {
        $chapter = $this->buildChapter(
            '<video src="https://v.example/a"></video><p>b<audio src="https://v.example/b"></audio></p>'
            . $this->buildEmbed(self::WATCH) . $this->buildEmbed(self::WATCH),
            $articleLanguage,
        );

        return $this->converter()->convert($chapter, [self::POSTER => 'images/1.jpg'], 'fr');
    }

    private function buildEmbed(string $url, ?string $posterUrl = null): string
    {
        $target = self::getContainer()->get(EmbedProviders::class)->resolve($url);
        self::assertNotNull($target);

        return new MediaMarkup()->embedLinkHtml(
            new EmbedTargetModel($target->url, $posterUrl ?? $target->posterUrl, $target->label),
        );
    }

    private function converter(): EpubBodyConverter
    {
        return new EpubBodyConverter(
            self::getContainer()->get(TranslatorInterface::class),
            self::getContainer()->get(EmbedProviders::class),
        );
    }
}
