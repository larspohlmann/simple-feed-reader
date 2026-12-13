<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Ingest\Support;

use App\Service\Ingestion\Ingest\Support\BodySiteLink;
use PHPUnit\Framework\TestCase;

final class BodySiteLinkTest extends TestCase
{
    private const string BUBBLES_BODY = '<p><a href="https://bubbles.town/entry/44838426">🫧 Open on Bubbles</a></p>'
        . '<p>AI might break the encryption.</p>';

    public function testFindsTheFirstLinkToTheSiteHost(): void
    {
        self::assertSame(
            'https://bubbles.town/entry/44838426',
            BodySiteLink::findLink(self::BUBBLES_BODY, 'bubbles.town', 'https://modelsandrisk.org/blog/x/'),
        );
    }

    public function testFoldsWwwAndCase(): void
    {
        $body = '<p><a href="https://WWW.Bubbles.town/entry/1">Open</a></p>';

        self::assertSame(
            'https://WWW.Bubbles.town/entry/1',
            BodySiteLink::findLink($body, 'bubbles.town', 'https://other.example/x'),
        );
    }

    public function testIgnoresTheSiteRoot(): void
    {
        $body = '<p><a href="https://bubbles.town/">Home</a></p>';

        self::assertNull(BodySiteLink::findLink($body, 'bubbles.town', 'https://other.example/x'));
    }

    public function testIgnoresTheEntryItself(): void
    {
        $body = '<p><a href="https://bubbles.town/entry/1">Self</a></p>';

        self::assertNull(BodySiteLink::findLink($body, 'bubbles.town', 'https://bubbles.town/entry/1'));
    }

    public function testIgnoresRelativeAndNonHttpLinks(): void
    {
        $body = '<a href="/entry/1">a</a><a href="mailto:x@bubbles.town">b</a><a>c</a>';

        self::assertNull(BodySiteLink::findLink($body, 'bubbles.town', null));
    }

    public function testNoBodyHasNoLink(): void
    {
        self::assertNull(BodySiteLink::findLink(null, 'bubbles.town', null));
    }

    public function testRemovesALinkOnlyParagraph(): void
    {
        self::assertSame(
            '<p>AI might break the encryption.</p>',
            BodySiteLink::withoutLinkOnlyBlock(self::BUBBLES_BODY, 'https://bubbles.town/entry/44838426'),
        );
    }

    public function testRemovesALinkOnlyDivWithWhitespace(): void
    {
        $body = "<div>\n <a href=\"https://agg.example/p/1\">Open</a>\n</div><p>Text</p>";

        self::assertSame('<p>Text</p>', BodySiteLink::withoutLinkOnlyBlock($body, 'https://agg.example/p/1'));
    }

    public function testKeepsAParagraphWithText(): void
    {
        $body = '<p>Read it <a href="https://agg.example/p/1">here</a> today</p>';

        self::assertSame($body, BodySiteLink::withoutLinkOnlyBlock($body, 'https://agg.example/p/1'));
    }

    public function testKeepsALinkOnlyBlockToAnotherHref(): void
    {
        $body = '<p><a href="https://agg.example/p/2">other</a></p>';

        self::assertSame($body, BodySiteLink::withoutLinkOnlyBlock($body, 'https://agg.example/p/1'));
    }

    public function testReturnsTheInputUnchangedWhenNothingMatches(): void
    {
        $body = '<p>caf&eacute; &amp; <b>bold</b></p>';

        self::assertSame($body, BodySiteLink::withoutLinkOnlyBlock($body, 'https://agg.example/p/1'));
    }
}
