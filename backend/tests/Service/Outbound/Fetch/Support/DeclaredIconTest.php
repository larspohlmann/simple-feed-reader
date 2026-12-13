<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch\Support;

use App\Service\Foundation\Html\Support\HtmlDocumentParser;
use App\Service\Outbound\Fetch\Pass\PageUrls;
use App\Service\Outbound\Fetch\Support\DeclaredIcon;
use PHPUnit\Framework\TestCase;

final class DeclaredIconTest extends TestCase
{
    public function testPicksTheLargestDeclaredIcon(): void
    {
        $icon = $this->findIn(
            '<link rel="icon" sizes="16x16" href="https://a.example/16.png">'
            . '<link rel="icon" sizes="32x32 64x64" href="https://a.example/64.png">'
            . '<link rel="icon" sizes="48x48" href="https://a.example/48.png">',
        );

        self::assertSame('https://a.example/64.png', $icon);
    }

    public function testScalableIconBeatsRasterSizes(): void
    {
        $icon = $this->findIn(
            '<link rel="apple-touch-icon" sizes="180x180" href="https://a.example/180.png">'
            . '<link rel="icon" sizes="any" href="https://a.example/icon.svg">',
        );

        self::assertSame('https://a.example/icon.svg', $icon);
    }

    public function testMatchesShortcutAndAppleTouchIcons(): void
    {
        self::assertSame(
            'https://a.example/s.ico',
            $this->findIn('<link rel="shortcut icon" href="https://a.example/s.ico">'),
        );
        self::assertSame(
            'https://a.example/t.png',
            $this->findIn('<link rel="apple-touch-icon" href="https://a.example/t.png">'),
        );
    }

    public function testResolvesRelativeHrefAgainstThePage(): void
    {
        self::assertSame(
            'https://site.example/i.png',
            $this->findIn('<link rel="icon" href="/i.png">', 'https://site.example/a/b'),
        );
    }

    public function testSkipsDataAndPlainHttpIcons(): void
    {
        $icon = $this->findIn(
            '<link rel="icon" href="data:image/png;base64,AAAA">'
            . '<link rel="icon" href="http://a.example/i.png">',
        );

        self::assertNull($icon);
    }

    public function testNoIconLinkGivesNull(): void
    {
        self::assertNull($this->findIn('<link rel="stylesheet" href="/s.css">'));
    }

    private function findIn(string $head, string $pageUrl = 'https://a.example/'): ?string
    {
        $document = HtmlDocumentParser::parseOrEmpty('<html><head>' . $head . '</head><body></body></html>');

        return DeclaredIcon::findIn($document, new PageUrls($pageUrl));
    }
}
