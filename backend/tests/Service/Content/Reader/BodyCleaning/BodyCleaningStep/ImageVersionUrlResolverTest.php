<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\Reader\BodyCleaning\BodyCleaningStep;

use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\ImageVersionUrlResolver;
use App\Service\Foundation\Html\DesktopViewport;
use App\Service\Foundation\Html\ImageVersions;
use App\Tests\Support\BodyCleaningInputs;
use App\Tests\Support\BodyCleaningPasses;
use App\Tests\Support\ParsesHtml;
use Dom\Element;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageVersionUrlResolverTest extends TestCase
{
    use ParsesHtml;

    public function testResolvesRelativeVersionsAgainstThePage(): void
    {
        $image = $this->cleanedImage(
            'https://site.test/post',
            '/a-800.jpg 800w, https://cdn.test/a-1600.jpg 1600w',
        );

        self::assertSame(
            'https://site.test/a-800.jpg 800w, https://cdn.test/a-1600.jpg 1600w',
            $image->getAttribute('data-srcset'),
        );
    }

    public function testResolvesEveryKindOfRelativeReference(): void
    {
        $image = $this->cleanedImage('https://site.test/post/1', '/img/a.jpg 800w, //cdn.test/b.jpg 1600w, c.jpg 400w');

        self::assertSame(
            'https://site.test/img/a.jpg 800w, https://cdn.test/b.jpg 1600w, https://site.test/post/c.jpg 400w',
            $image->getAttribute('data-srcset'),
        );
    }

    public function testKeepsAnAbsoluteVersionVerbatim(): void
    {
        $image = $this->cleanedImage('https://site.test/post', 'HTTPS://CDN.test/a%20b.jpg 800w');

        self::assertSame('HTTPS://CDN.test/a%20b.jpg 800w', $image->getAttribute('data-srcset'));
    }

    public function testDropsAVersionThatResolvesToAForeignScheme(): void
    {
        $image = $this->cleanedImage('https://site.test/post', 'javascript:x 1w, https://cdn.test/a.jpg 800w');

        self::assertSame('https://cdn.test/a.jpg 800w', $image->getAttribute('data-srcset'));
    }

    /** @return iterable<string, array{string}> */
    public static function pagesWithoutAHost(): iterable
    {
        yield 'unparseable' => ['not a url'];
        yield 'mailto' => ['mailto:x'];
        yield 'file' => ['file:///x'];
    }

    #[DataProvider('pagesWithoutAHost')]
    public function testDropsRelativeVersionsAgainstAPageWithoutAHost(string $pageUrl): void
    {
        $image = $this->cleanedImage($pageUrl, '/a-800.jpg 800w, https://cdn.test/a-1600.jpg 1600w');

        self::assertSame('https://cdn.test/a-1600.jpg 1600w', $image->getAttribute('data-srcset'));
    }

    public function testDropsRelativeVersionsWithoutAPageUrl(): void
    {
        $image = $this->cleanedImage(null, '/a-800.jpg 800w, https://cdn.test/a-1600.jpg 1600w');

        self::assertSame('https://cdn.test/a-1600.jpg 1600w', $image->getAttribute('data-srcset'));
    }

    public function testRemovesAListLeftEmpty(): void
    {
        $image = $this->cleanedImage(null, '/a-800.jpg 800w');

        self::assertNull($image->getAttribute('data-srcset'));
    }

    private function cleanedImage(?string $pageUrl, string $versions): Element
    {
        $document = $this->document(
            '<html lang="en"><body><img src="https://site.test/a.jpg" data-srcset="' . $versions . '"></body></html>'
        );

        new ImageVersionUrlResolver(new ImageVersions(new DesktopViewport()))
            ->cleanIn(BodyCleaningPasses::over($document, BodyCleaningInputs::withPageUrl($pageUrl)));

        $image = $document->getElementsByTagName('img')->item(0);
        self::assertInstanceOf(Element::class, $image);

        return $image;
    }
}
