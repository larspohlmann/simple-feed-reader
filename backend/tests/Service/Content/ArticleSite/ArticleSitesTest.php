<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\ArticleSite;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\Feed;
use App\Enum\SourceFormat;
use App\Service\Content\ArticleSite\ArticleSites;
use App\Service\Content\ArticleSite\SiteIcon\SiteIconInterface;
use PHPUnit\Framework\TestCase;

final class ArticleSitesTest extends TestCase
{
    public function testBubblesEntryNamesTheAuthorSite(): void
    {
        $entry = $this->entry(
            'https://bubbles.example/feed.xml',
            'https://modelsandrisk.org/blog/x/',
            new EntryAuthor('Models and Risk - Blog', 'https://modelsandrisk.org'),
        );

        $site = $this->articleSites('https://modelsandrisk.org/favicon.ico')->findSite($entry);

        self::assertNotNull($site);
        self::assertSame('Models and Risk - Blog', $site->name);
        self::assertSame('https://modelsandrisk.org/blog/x/', $site->url);
        self::assertSame('https://modelsandrisk.org/favicon.ico', $site->iconUrl);
    }

    public function testFallsBackToTheHost(): void
    {
        $entry = $this->entry('https://bubbles.example/feed.xml', 'https://www.modelsandrisk.org/blog/x/');

        $site = $this->articleSites(null)->findSite($entry);

        self::assertNotNull($site);
        self::assertSame('modelsandrisk.org', $site->name);
        self::assertNull($site->iconUrl);
    }

    public function testAnAuthorOnAnotherHostDoesNotNameTheSite(): void
    {
        $entry = $this->entry(
            'https://bubbles.example/feed.xml',
            'https://modelsandrisk.org/blog/x/',
            new EntryAuthor('Someone', 'https://elsewhere.example/me'),
        );

        $site = $this->articleSites(null)->findSite($entry);

        self::assertNotNull($site);
        self::assertSame('modelsandrisk.org', $site->name);
    }

    public function testOwnSiteEntryHasNone(): void
    {
        $entry = $this->entry('https://www.blog.example/feed.xml', 'https://blog.example/posts/1');

        self::assertNull($this->articleSites('https://blog.example/favicon.ico')->findSite($entry));
    }

    public function testSocialFeedHasNone(): void
    {
        $entry = $this->entry(
            'https://social.example/feed',
            'https://elsewhere.example/a',
            null,
            SourceFormat::MASTODON_API,
        );

        self::assertNull($this->articleSites(null)->findSite($entry));
    }

    public function testUnknownFeedSiteHasNone(): void
    {
        $entry = $this->entry('https://feeds.feedburner.com/x', 'https://elsewhere.example/a');

        self::assertNull($this->articleSites(null)->findSite($entry));
    }

    public function testEntryWithoutUrlHasNone(): void
    {
        $entry = $this->entry('https://blog.example/feed.xml', null);

        self::assertNull($this->articleSites(null)->findSite($entry));
    }

    private function entry(
        string $feedUrl,
        ?string $entryUrl,
        ?EntryAuthor $author = null,
        string $sourceFormat = SourceFormat::XML,
    ): Entry {
        $feed = new Feed($feedUrl);
        $feed->setSourceFormat($sourceFormat);
        $now = new \DateTimeImmutable('2026-12-12 09:00:00');
        $entry = new Entry($feed, 'guid', $entryUrl, 'Title', $now, $now);
        if ($author !== null) {
            $entry->setAuthor($author);
        }

        return $entry;
    }

    private function articleSites(?string $knownIcon): ArticleSites
    {
        $icons = $this->createStub(SiteIconInterface::class);
        $icons->method('findKnownIcon')->willReturn($knownIcon);

        return new ArticleSites($icons);
    }
}
