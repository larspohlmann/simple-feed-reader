<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Ingest;

use App\Entity\Discussion;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Enum\CommentsLoad;
use App\Enum\SourceFormat;
use App\Service\Ingestion\Ingest\BodySiteDiscussion;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use PHPUnit\Framework\TestCase;

final class BodySiteDiscussionTest extends TestCase
{
    private const string LINK = 'https://bubbles.town/entry/44838426';
    private const string LINK_PARAGRAPH = '<p><a href="' . self::LINK . '">🫧 Open on Bubbles</a></p>';

    public function testBubblesEntryGetsTheDiscussionAndLosesTheLinkParagraph(): void
    {
        $entry = $this->entry(
            'https://modelsandrisk.org/blog/x/',
            self::LINK_PARAGRAPH . '<p>AI might break the encryption.</p>',
        );

        $result = new BodySiteDiscussion()->apply($entry, $this->bubblesFeed());

        self::assertSame(self::LINK, $result->discussion->url);
        self::assertStringStartsWith('<p>AI might', (string) $result->contentHtml);
        self::assertSame('https://modelsandrisk.org/blog/x/', $result->url);
    }

    public function testExplicitCommentsPageWins(): void
    {
        $page = 'https://news.ycombinator.com/item?id=1';
        $entry = $this->entry(
            'https://example.org/story',
            '<p><a href="' . $page . '">Comments</a></p>',
            Discussion::fromPageAndFeed($page, null, CommentsLoad::Manual),
        );
        $feed = new Feed('https://news.ycombinator.com/rss');

        self::assertSame($entry, new BodySiteDiscussion()->apply($entry, $feed));
    }

    public function testOwnSiteEntryIsUntouched(): void
    {
        $body = '<p>See <a href="https://blog.example/post-1">before</a></p>';
        $entry = $this->entry('https://blog.example/post-2', $body);

        self::assertSame($entry, new BodySiteDiscussion()->apply($entry, new Feed('https://blog.example/feed')));
    }

    public function testEntryWithoutSiteLinkIsUntouched(): void
    {
        $entry = $this->entry('https://other.example/x', '<p>Nothing here</p>');

        self::assertSame($entry, new BodySiteDiscussion()->apply($entry, $this->bubblesFeed()));
    }

    public function testLinkInsideASentenceIsTakenAndTextKept(): void
    {
        $body = '<p>Discuss <a href="' . self::LINK . '">on Bubbles</a> now</p>';

        $result = new BodySiteDiscussion()->apply($this->entry('https://other.example/x', $body), $this->bubblesFeed());

        self::assertSame(self::LINK, $result->discussion->url);
        self::assertSame($body, $result->contentHtml);
    }

    public function testFeedSummaryLosesTheLinkParagraphToo(): void
    {
        $entry = new ParsedEntryModel(
            guid: 'g',
            url: 'https://other.example/x',
            headline: Headline::fromFeed('T'),
            author: null,
            summary: self::LINK_PARAGRAPH . '<p>Summary text</p>',
            contentHtml: self::LINK_PARAGRAPH . '<p>Body text</p>',
            publishedAt: null,
        );

        $result = new BodySiteDiscussion()->apply($entry, $this->bubblesFeed());

        self::assertSame('<p>Summary text</p>', $result->summary);
        self::assertSame('<p>Body text</p>', $result->contentHtml);
    }

    public function testEntryWithoutAUrlStillGetsTheDiscussion(): void
    {
        $entry = $this->entry(null, self::LINK_PARAGRAPH . '<p>Text</p>');

        $result = new BodySiteDiscussion()->apply($entry, $this->bubblesFeed());

        self::assertSame(self::LINK, $result->discussion->url);
    }

    public function testSocialFeedIsUntouched(): void
    {
        $feed = new Feed('https://mastodon.social/lists/42');
        $feed->setSiteUrl('https://mastodon.social/lists/42');
        $feed->setSourceFormat(SourceFormat::MASTODON_API);
        $entry = $this->entry(
            'https://fosstodon.org/@carol/99',
            '<p>Hi <a href="https://mastodon.social/@alice">@alice</a></p>'
            . '<p><a href="https://mastodon.social/@bob/1">https://mastodon.social/@bob/1</a></p>',
        );

        self::assertSame($entry, new BodySiteDiscussion()->apply($entry, $feed));
    }

    private function bubblesFeed(): Feed
    {
        $feed = new Feed('https://bubbles.town/feed/votes/2');
        $feed->setSiteUrl('https://bubbles.town/');

        return $feed;
    }

    private function entry(?string $url, string $contentHtml, ?Discussion $discussion = null): ParsedEntryModel
    {
        return new ParsedEntryModel(
            guid: 'g',
            url: $url,
            headline: Headline::fromFeed('T'),
            author: null,
            summary: null,
            contentHtml: $contentHtml,
            publishedAt: null,
            discussion: $discussion,
        );
    }
}
