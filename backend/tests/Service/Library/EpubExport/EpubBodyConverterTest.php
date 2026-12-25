<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport;

use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Content\Reader\Media\MediaMarkup;
use App\Service\Content\Reader\Media\Model\EmbedTargetModel;
use App\Service\Library\EpubExport\EpubBodyConverter;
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
            '<p lang="ar" dir="rtl" title="t">a</p><ol start="3"><li>b</li></ol>'
            . '<table><tbody><tr><td colspan="2" rowspan="3">c</td></tr></tbody></table>',
            $this->convert(
                '<p lang="ar" dir="rtl" title="t" class="x" id="y" style="z">a</p>'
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
            '<figure><img src="images/1.jpg"/></figure>',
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
            '<video src="https://v.example/a"></video><audio src="https://v.example/b"></audio>',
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

    public function testDeepNestingIsFlattenedToWhatAReaderCanOpen(): void
    {
        $xhtml = $this->convert(str_repeat('<div><b>', 15000) . 'deep<br>end');

        self::assertStringContainsString('deep<br/>end', $xhtml);
        self::assertSame(100, substr_count($xhtml, '<div>') + substr_count($xhtml, '<b>'));
    }

    /** @param array<string, string> $imagePaths */
    private function convert(string $html, array $imagePaths = []): string
    {
        $xhtml = $this->converter()->convert($html, $imagePaths, 'en');
        \Dom\XMLDocument::createFromString('<body xmlns="http://www.w3.org/1999/xhtml">' . $xhtml . '</body>');

        return $xhtml;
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
