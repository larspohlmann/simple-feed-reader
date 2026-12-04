<?php

declare(strict_types=1);

namespace App\Tests\Service\Foundation\Sanitize;

use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntrySanitizerTest extends TestCase
{
    private EntrySanitizer $sanitizer;

    protected function setUp(): void
    {
        $this->sanitizer = new EntrySanitizer(new TrailingBlankRemover());
    }

    public function testStripsScriptsAndEventHandlers(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            /** @lang TEXT */
            '<p onclick="evil()">Hi</p><script>alert(1)</script><img src="x" onerror="evil()">',
        );

        self::assertStringNotContainsString('script', $clean);
        self::assertStringNotContainsString('onclick', $clean);
        self::assertStringNotContainsString('onerror', $clean);
        self::assertStringContainsString('<p>Hi</p>', $clean);
    }

    public function testKeepsTheValidTextOfABodyWithAnInvalidByte(): void
    {
        $clean = (string) $this->sanitizer->sanitize("<p>ok \xB1 end</p>");

        self::assertStringContainsString('ok ', $clean);
        self::assertStringContainsString(' end', $clean);
        self::assertTrue(mb_check_encoding($clean, 'UTF-8'));
    }

    public function testStripsJavascriptUrls(): void
    {
        $clean = (string) $this->sanitizer->sanitize('<a href="javascript:alert(1)">x</a>');

        self::assertStringNotContainsString('javascript:', $clean);
    }

    public function testKeepsFormattingImagesAndLinks(): void
    {
        $html = '<p>Some <strong>bold</strong> text with <img src="https://example.com/pic.jpg" alt="pic"> '
            . 'and a <a href="https://example.com/">link</a>.</p>';
        $clean = (string) $this->sanitizer->sanitize($html);

        self::assertStringContainsString('<strong>bold</strong>', $clean);
        self::assertStringContainsString('src="https://example.com/pic.jpg"', $clean);
        self::assertStringContainsString('href="https://example.com/"', $clean);
    }

    public function testKeepsTheNarrationClassOnAnAudioPlayer(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<audio class="reader-narration" controls src="https://x.test/full.mp3"></audio>',
        );

        self::assertStringContainsString('class="reader-narration"', $clean);
    }

    public function testStillStripsClassFromOtherElements(): void
    {
        $clean = (string) $this->sanitizer->sanitize('<p class="lead">Text</p>');

        self::assertStringNotContainsString('class=', $clean);
        self::assertStringContainsString('Text', $clean);
    }

    public function testForcesSafeLinkAttributes(): void
    {
        $clean = (string) $this->sanitizer->sanitize('<a href="https://example.com/">link</a>');

        self::assertStringContainsString('rel="noopener noreferrer"', $clean);
        self::assertStringContainsString('target="_blank"', $clean);
    }

    public function testStripsXmlNamespaceArtifactsFromAtomXhtmlContent(): void
    {
        $fromAtom = '<div xmlns="http://www.w3.org/1999/xhtml"><p>Inline <strong>xhtml</strong> body.</p></div>';
        $clean = (string) $this->sanitizer->sanitize($fromAtom);

        self::assertStringNotContainsString('xmlns', $clean);
        self::assertStringContainsString('<strong>xhtml</strong>', $clean);
    }

    public function testStripsDangerousEmbeddedContent(): void
    {
        $dirty = /** @lang TEXT */ '<iframe src="https://evil.example.com/"></iframe>'
            . '<object data="evil.swf"></object>'
            . '<embed src="evil.swf">'
            . '<form action="https://evil.example.com/"><input name="pw" type="password"></form>'
            . '<style>body { display: none }</style>';
        $clean = (string) $this->sanitizer->sanitize($dirty);

        self::assertStringNotContainsString('iframe', $clean);
        self::assertStringNotContainsString('<object', $clean);
        self::assertStringNotContainsString('<embed', $clean);
        self::assertStringNotContainsString('<form', $clean);
        self::assertStringNotContainsString('<input', $clean);
        self::assertStringNotContainsString('display: none', $clean);
    }

    public function testStripsDataUriImages(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            /** @lang TEXT */
            '<img src="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">',
        );

        self::assertStringNotContainsString('data:', $clean);
    }

    /**
     * Both bodies of article HTML cross this barrier — the feed's on ingest and
     * the extracted one on every reader request — so trimming the blank tail
     * here is what keeps it out of every client's article.
     */
    public function testTrimsTheBlankTailAFeedLeftBehind(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            "<p>The last sentence.</p>\n<p>&nbsp;</p>\n<p></p>\n<br>\n\n  ",
        );

        self::assertSame('<p>The last sentence.</p>', $clean);
    }

    public function testEmptyInputBecomesNull(): void
    {
        self::assertNull($this->sanitizer->sanitize(null));
        self::assertNull($this->sanitizer->sanitize('   '));
        self::assertNull($this->sanitizer->sanitize('<script>only evil</script>'));
        // Nothing but a tail is not an article either.
        self::assertNull($this->sanitizer->sanitize('<p>&nbsp;</p><p></p><br>'));
    }

    public function testKeepsTheSlideshowFigureMarker(): void
    {
        $html = '<figure class="reader-slideshow"><ol><li>'
            . '<img src="https://img/1.jpg" alt="a" loading="eager"></li>'
            . '<li><img src="https://img/2.jpg" alt="b" loading="lazy"></li></ol></figure>';

        $clean = $this->sanitizer->sanitize($html);

        self::assertNotNull($clean);
        self::assertStringContainsString('class="reader-slideshow"', $clean);
        self::assertSame(2, substr_count($clean, '<img'));
    }

    public function testStripsAHostileAttributeInsideTheSlideshow(): void
    {
        $html = '<figure class="reader-slideshow" onclick="steal()"><ol>'
            . '<li><img src="https://img/1.jpg" alt="a"></li>'
            . '<li><img src="https://img/2.jpg" alt="b"></li></ol></figure>';

        $clean = $this->sanitizer->sanitize($html);

        self::assertNotNull($clean);
        self::assertStringNotContainsString('onclick', $clean);
        self::assertStringContainsString('class="reader-slideshow"', $clean);
    }

    public function testKeepsTheClipTitleAndItsDurationTimeOnAnAudioPlayer(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<audio controls preload="none" src="https://x.test/a.mp3" title="Clip" onplay="evil()">'
            . '<time datetime="PT2871S">47:51</time></audio>',
        );

        self::assertStringContainsString('title="Clip"', $clean);
        self::assertStringContainsString('<time datetime="PT2871S">47:51</time></audio>', $clean);
        self::assertStringNotContainsString('onplay', $clean);
    }

    public function testKeepsAValidImageVersionList(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<img src="https://x.test/a.jpg" '
            . 'data-srcset="https://x.test/a-800.jpg 800w, https://x.test/a-1600.jpg 1600w">',
        );

        self::assertStringContainsString(
            'data-srcset="https://x.test/a-800.jpg 800w, https://x.test/a-1600.jpg 1600w"',
            $clean,
        );
    }

    public function testRebuildsAMixedVersionListFromItsHttpCandidates(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<img src="https://x.test/a.jpg" data-srcset="javascript:alert(1) 800w, https://x.test/b.jpg 1600w, '
            . 'data:image/png;base64,AAAA 400w, /relative.jpg 1200w, http://x.test/c.jpg 2x, https://x.test/d.jpg">',
        );

        self::assertStringContainsString('data-srcset="https://x.test/b.jpg 1600w"', $clean);
        self::assertStringNotContainsString('javascript:', $clean);
        self::assertStringNotContainsString('data:image', $clean);
        self::assertStringNotContainsString('relative.jpg', $clean);
        self::assertStringNotContainsString('d.jpg', $clean);
    }

    public function testRebuildsADensityListFromItsHttpCandidates(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<img src="https://x.test/a.jpg" data-srcset="javascript:alert(1) 1x, https://x.test/b.jpg 1x, '
            . 'http://x.test/c.jpg 2x, https://x.test/d.jpg">',
        );

        self::assertStringContainsString('data-srcset="https://x.test/b.jpg 1x, http://x.test/c.jpg 2x"', $clean);
    }

    public function testDropsTheDensityCandidatesOfAListThatAlsoDeclaresWidths(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<img src="https://x.test/a.jpg" data-srcset="https://x.test/b.jpg 1600w, http://x.test/c.jpg 2x">',
        );

        self::assertStringContainsString('data-srcset="https://x.test/b.jpg 1600w"', $clean);
        self::assertStringNotContainsString('c.jpg', $clean);
    }

    public function testKeepsAnUppercaseSchemeCandidate(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<img src="https://x.test/a.jpg" data-srcset="HTTP://x.test/a.jpg 800w">',
        );

        self::assertStringContainsString('data-srcset="HTTP://x.test/a.jpg 800w"', $clean);
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeCandidates(): iterable
    {
        yield 'javascript' => ['javascript:alert(1) 800w'];
        yield 'uppercase javascript' => ['JaVaScRiPt:alert(1) 800w'];
        yield 'data' => ['data:image/png;base64,AAAA 800w'];
        yield 'vbscript' => ['vbscript:msgbox(1) 800w'];
        yield 'protocol-relative' => ['//evil.test/a.jpg 800w'];
        yield 'relative path' => ['/relative.jpg 800w'];
        yield 'bare relative' => ['relative.jpg 800w'];
        yield 'tab inside the scheme' => ["java\tscript:alert(1) 800w"];
        yield 'newline inside the scheme' => ["java\nscript:alert(1) 800w"];
        yield 'leading control character' => ["\x01javascript:alert(1) 800w"];
        yield 'no descriptor' => ['https://x.test/a.jpg'];
        yield 'zero width' => ['https://x.test/a.jpg 0w'];
        yield 'zero density' => ['https://x.test/a.jpg 0x'];
        yield 'fractional zero density' => ['https://x.test/a.jpg 0.0x'];
    }

    #[DataProvider('unsafeCandidates')]
    public function testDropsAVersionListWithNothingUsable(string $candidate): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<img src="https://x.test/a.jpg" data-srcset="' . $candidate . '">',
        );

        self::assertStringNotContainsString('data-srcset', $clean);
        self::assertStringNotContainsString('alert', $clean);
        self::assertStringContainsString('src="https://x.test/a.jpg"', $clean);
    }

    public function testKeepsACommaBearingVersionWhole(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<img src="https://x.test/a.jpg" data-srcset="https://cdn.test/w_800,c_limit,f_auto/a.jpg 800w">',
        );

        self::assertStringContainsString('data-srcset="https://cdn.test/w_800,c_limit,f_auto/a.jpg 800w"', $clean);
    }

    public function testStripsDataSrcsetFromOtherElements(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<p data-srcset="https://x.test/a.jpg 800w">x</p>'
            . '<a href="https://x.test/" data-srcset="https://x.test/a.jpg 800w">y</a>',
        );

        self::assertStringNotContainsString('data-srcset', $clean);
    }

    public function testStillStripsSrcsetFromAnImage(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<img src="https://x.test/a.jpg" srcset="https://x.test/a-800.jpg 800w">',
        );

        self::assertStringNotContainsString(' srcset=', $clean);
        self::assertStringContainsString('src="https://x.test/a.jpg"', $clean);
    }

    public function testStripsIdsAndNamesThatWouldClobberPageGlobals(): void
    {
        $clean = (string) $this->sanitizer->sanitize(
            '<h2 id="PublicKeyCredential">Heading</h2><a href="https://x.test/" name="anchor">y</a>',
        );

        self::assertSame(
            '<h2>Heading</h2><a href="https://x.test/" rel="noopener noreferrer" target="_blank">y</a>',
            $clean,
        );
    }

    public function testUnwrapsRawTextElementsIntoTheirText(): void
    {
        $xmp = (string) $this->sanitizer->sanitize('<xmp>a < b</xmp><p>c</p>');
        $plaintext = (string) $this->sanitizer->sanitize('<p>c</p><plaintext>d < e');

        self::assertSame('a &lt; b<p>c</p>', $xmp);
        self::assertStringStartsWith('<p>c</p>d &lt; e', $plaintext);
    }
}
