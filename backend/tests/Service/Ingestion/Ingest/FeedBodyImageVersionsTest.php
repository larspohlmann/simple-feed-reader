<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Ingest;

use App\Service\Foundation\Html\DesktopViewport;
use App\Service\Foundation\Html\ImageVersions;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use App\Service\Ingestion\Ingest\FeedBodyImageVersions;
use PHPUnit\Framework\TestCase;

final class FeedBodyImageVersionsTest extends TestCase
{
    private FeedBodyImageVersions $versions;

    protected function setUp(): void
    {
        $this->versions = new FeedBodyImageVersions(new ImageVersions(new DesktopViewport()));
    }

    public function testReturnsABodyWithoutListsUnchanged(): void
    {
        $body = '<p>A &amp; B</p><img src="a.jpg">';

        self::assertSame($body, $this->versions->resolveVersionsIn($body, 'https://example.com/post'));
    }

    public function testKeepsNull(): void
    {
        self::assertNull($this->versions->resolveVersionsIn(null, 'https://example.com/post'));
    }

    public function testWritesResolvedVersionsAndLeavesTheSrc(): void
    {
        $body = '<img src="https://example.com/a.jpg" '
            . 'srcset="https://example.com/a-800.jpg 800w, /a-1600.jpg 1600w">';

        $result = $this->versions->resolveVersionsIn($body, 'https://example.com/post');

        self::assertStringContainsString('src="https://example.com/a.jpg"', (string) $result);
        self::assertStringContainsString(
            'data-srcset="https://example.com/a-800.jpg 800w, https://example.com/a-1600.jpg 1600w"',
            (string) $result,
        );
    }

    public function testKeepsAnAbsoluteVersionVerbatimAndResolvesAProtocolRelativeOne(): void
    {
        $body = '<img src="https://example.com/a.jpg" '
            . 'srcset="HTTPS://CDN.test/a%20b.jpg 800w, //cdn.test/c.jpg 1600w">';

        $result = $this->versions->resolveVersionsIn($body, 'https://example.com/post');

        self::assertStringContainsString(
            'data-srcset="HTTPS://CDN.test/a%20b.jpg 800w, https://cdn.test/c.jpg 1600w"',
            (string) $result,
        );
    }

    public function testDropsRelativeVersionsAgainstAnEntryUrlWithoutAHost(): void
    {
        $body = '<img src="https://x.test/a.jpg" srcset="/a-800.jpg 800w, https://x.test/a-1600.jpg 1600w">';

        $result = $this->versions->resolveVersionsIn($body, 'not a url');

        self::assertStringContainsString('data-srcset="https://x.test/a-1600.jpg 1600w"', (string) $result);
    }

    public function testReadsAFeedPicture(): void
    {
        $body = '<picture><source type="image/avif" srcset="https://example.com/a.avif 1200w">'
            . '<img src="https://example.com/a.jpg"></picture>';

        $result = $this->versions->resolveVersionsIn($body, 'https://example.com/post');

        self::assertStringContainsString('data-srcset="https://example.com/a.avif 1200w"', (string) $result);
        self::assertStringContainsString('src="https://example.com/a.jpg"', (string) $result);
    }

    public function testDropsRelativeVersionsWithoutAnEntryUrl(): void
    {
        $result = $this->versions->resolveVersionsIn('<img src="https://x.test/a.jpg" srcset="/a-800.jpg 800w">', null);

        self::assertStringNotContainsString('data-srcset', (string) $result);
    }

    public function testKeepsTextByteForByteAcrossTheRoundTrip(): void
    {
        $body = '<p>Ä &amp; B</p><img src="https://x.test/a.jpg" srcset="https://x.test/a-800.jpg 800w">';

        $result = $this->versions->resolveVersionsIn($body, null);

        $sanitised = new EntrySanitizer(new TrailingBlankRemover())->sanitize($result);
        self::assertStringContainsString('<p>Ä &amp; B</p>', (string) $sanitised);
        self::assertStringContainsString('data-srcset="https://x.test/a-800.jpg 800w"', (string) $sanitised);
    }

    public function testReadsUppercaseAttributeNames(): void
    {
        $body = '<IMG SRC="https://x.test/a.jpg" SRCSET="https://x.test/a-800.jpg 800w">';

        $result = $this->versions->resolveVersionsIn($body, null);

        self::assertStringContainsString('data-srcset="https://x.test/a-800.jpg 800w"', (string) $result);
    }

    public function testKeepsTextThatOnlyMentionsSrcsetByteForByte(): void
    {
        $result = $this->versions->resolveVersionsIn('<p>use srcset for Ä &amp; B</p>', null);

        $sanitised = new EntrySanitizer(new TrailingBlankRemover())->sanitize($result);
        self::assertSame('<p>use srcset for Ä &amp; B</p>', $sanitised);
    }
}
