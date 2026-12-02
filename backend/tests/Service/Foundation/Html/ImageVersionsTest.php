<?php

declare(strict_types=1);

namespace App\Tests\Service\Foundation\Html;

use App\Service\Foundation\Html\DesktopViewport;
use App\Service\Foundation\Html\ImageVersions;
use App\Service\Foundation\Html\Model\SrcsetCandidateModel;
use App\Service\Foundation\Html\Support\Srcset;
use App\Tests\Support\ParsesHtml;
use Dom\Element;
use PHPUnit\Framework\TestCase;

final class ImageVersionsTest extends TestCase
{
    use ParsesHtml;

    private ImageVersions $imageVersions;

    protected function setUp(): void
    {
        $this->imageVersions = new ImageVersions(new DesktopViewport());
    }

    public function testCollectsTheImagesOwnListsInOrder(): void
    {
        $list = $this->collected(
            '<img src="https://x.test/a.jpg" srcset="https://x.test/a-400.jpg 400w"'
            . ' data-srcset="https://x.test/a-800.jpg 800w" data-lazy-srcset="https://x.test/a-1600.jpg 1600w">'
        );

        self::assertSame(
            'https://x.test/a-400.jpg 400w, https://x.test/a-800.jpg 800w, https://x.test/a-1600.jpg 1600w',
            $list,
        );
    }

    public function testAddsTheWidthCandidatesOfRenderablePictureSources(): void
    {
        $list = $this->collected($this->picture(
            '<source type="image/webp" srcset="https://x.test/a-800.webp 800w, https://x.test/a-1600.webp 1600w">'
        ));

        self::assertSame(
            'https://x.test/a-400.jpg 400w, https://x.test/a-800.webp 800w, https://x.test/a-1600.webp 1600w',
            $list,
        );
    }

    public function testSkipsASourceOfAnUnknownType(): void
    {
        $list = $this->collected($this->picture('<source type="image/jxl" srcset="https://x.test/a.jxl 2000w">'));

        self::assertSame('https://x.test/a-400.jpg 400w', $list);
    }

    public function testTakesASourceWithoutAType(): void
    {
        $list = $this->collected($this->picture('<source srcset="https://x.test/a-900.jpg 900w">'));

        self::assertSame('https://x.test/a-400.jpg 400w, https://x.test/a-900.jpg 900w', $list);
    }

    public function testSkipsAnArtDirectedSourceTheDesktopViewportRejects(): void
    {
        $list = $this->collected($this->picture(
            '<source media="(max-width: 600px)" srcset="https://x.test/square-1200.jpg 1200w">'
            . '<source media="(min-width: 1024px)" srcset="https://x.test/wide-2000.jpg 2000w">'
        ));

        self::assertSame('https://x.test/a-400.jpg 400w, https://x.test/wide-2000.jpg 2000w', $list);
    }

    public function testTakesNoDensityCandidateFromASource(): void
    {
        $list = $this->collected(
            '<picture><source srcset="https://x.test/a@2x.jpg 2x">'
            . '<img src="https://x.test/a.jpg" srcset="https://x.test/a.jpg 1x"></picture>'
        );

        self::assertSame('https://x.test/a.jpg 1x', $list);
    }

    public function testRemovesADuplicateUrlKeepingTheFirst(): void
    {
        $list = $this->collected(
            '<img srcset="https://x.test/a.jpg 800w" data-srcset="https://x.test/a.jpg 1600w">'
        );

        self::assertSame('https://x.test/a.jpg 800w', $list);
    }

    public function testDropsUnusableSchemesAndBareCandidates(): void
    {
        $list = $this->collected(
            '<img srcset="data:image/png;base64,AAAA 10w, javascript:x 20w, https://x.test/b.jpg,'
            . ' https://x.test/c.jpg 2x">'
        );

        self::assertSame('https://x.test/c.jpg 2x', $list);
    }

    public function testKeepsOnlyWidthCandidatesWhenTheListMixesKinds(): void
    {
        $list = $this->collected('<img srcset="https://x.test/a.jpg 1x, https://x.test/b.jpg 800w">');

        self::assertSame('https://x.test/b.jpg 800w', $list);
    }

    public function testCollectsNothingForAnImageWithoutLists(): void
    {
        self::assertSame([], $this->imageVersions->collectFor($this->image('<img src="https://x.test/a.jpg">')));
    }

    public function testResolvesRelativeCandidatesAgainstTheBase(): void
    {
        $resolved = $this->imageVersions->resolveAgainst($this->mixedCandidates(), 'https://site.test/post/1');

        self::assertSame(
            'https://site.test/img/a.jpg 800w, https://cdn.test/b.jpg 1600w, https://site.test/post/c.jpg 400w,'
            . ' https://x.test/d.jpg 2000w',
            Srcset::buildList($resolved),
        );
    }

    public function testDropsRelativeCandidatesWithoutABase(): void
    {
        $resolved = $this->imageVersions->resolveAgainst($this->mixedCandidates(), null);

        self::assertSame('https://x.test/d.jpg 2000w', Srcset::buildList($resolved));
    }

    public function testDropsRelativeCandidatesAgainstAnUnparseableBase(): void
    {
        $resolved = $this->imageVersions->resolveAgainst($this->mixedCandidates(), 'not a url');

        self::assertSame('https://x.test/d.jpg 2000w', Srcset::buildList($resolved));
    }

    public function testDropsRelativeCandidatesAgainstABaseWithoutAHost(): void
    {
        $candidates = Srcset::candidates('/a.jpg 800w');

        self::assertSame([], $this->imageVersions->resolveAgainst($candidates, 'mailto:x'));
        self::assertSame([], $this->imageVersions->resolveAgainst($candidates, 'file:///x'));
    }

    public function testDropsARelativeCandidateThatResolvesToAForeignScheme(): void
    {
        $candidates = Srcset::candidates('javascript:x 1w');

        self::assertSame([], $this->imageVersions->resolveAgainst($candidates, 'https://site.test/post/1'));
    }

    public function testTakesASourceWhoseTypeDiffersInCaseAndWhitespace(): void
    {
        $list = $this->collected($this->picture(
            '<source type=" IMAGE/WEBP " srcset="https://x.test/a-800.webp 800w">'
        ));

        self::assertSame('https://x.test/a-400.jpg 400w, https://x.test/a-800.webp 800w', $list);
    }

    public function testWritesTheListIntoDataSrcset(): void
    {
        $image = $this->image('<img src="https://x.test/a.jpg">');

        $this->imageVersions->writeInto(
            $image,
            Srcset::candidates('https://x.test/a.jpg 800w, https://x.test/b.jpg 1x'),
        );

        self::assertSame('https://x.test/a.jpg 800w, https://x.test/b.jpg 1x', $image->getAttribute('data-srcset'));
    }

    public function testRemovesDataSrcsetWhenNothingIsLeft(): void
    {
        $image = $this->image('<img data-srcset="javascript:x 1w">');

        $this->imageVersions->writeInto($image, []);

        self::assertFalse($image->hasAttribute('data-srcset'));
    }

    /** @return list<SrcsetCandidateModel> */
    private function mixedCandidates(): array
    {
        return Srcset::candidates(
            '/img/a.jpg 800w, //cdn.test/b.jpg 1600w, c.jpg 400w, https://x.test/d.jpg 2000w'
        );
    }

    private function picture(string $sources): string
    {
        return '<picture>' . $sources
            . '<img src="https://x.test/a.jpg" srcset="https://x.test/a-400.jpg 400w"></picture>';
    }

    private function collected(string $html): ?string
    {
        return Srcset::buildList($this->imageVersions->collectFor($this->image($html)));
    }

    private function image(string $html): Element
    {
        $image = $this->document('<body>' . $html)->getElementsByTagName('img')[0];
        self::assertInstanceOf(Element::class, $image);

        return $image;
    }
}
