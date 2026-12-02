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
