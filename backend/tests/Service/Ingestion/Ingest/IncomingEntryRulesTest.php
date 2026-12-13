<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Ingest;

use App\Entity\Feed;
use App\Entity\Headline;
use App\Service\Ingestion\Ingest\BodySiteDiscussion;
use App\Service\Ingestion\Ingest\IncomingEntryRules;
use App\Service\Ingestion\Ingest\PlatformEntryRule\RedditEntryRule;
use App\Service\Ingestion\Ingest\PlatformEntryRules;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use PHPUnit\Framework\TestCase;

final class IncomingEntryRulesTest extends TestCase
{
    public function testAPlatformDiscussionIsKeptOverTheBodyLink(): void
    {
        $feed = new Feed('https://www.reddit.com/r/PHP/.rss');
        $body = '<p><a href="https://www.reddit.com/r/PHP/comments/1abc/t/other">more</a></p>';

        $result = $this->rules()->apply(
            $this->entry('https://www.reddit.com/r/PHP/comments/1abc/t/', $body),
            $feed,
        );

        self::assertSame('https://www.reddit.com/r/PHP/comments/1abc/t/', $result->discussion->url);
        self::assertNull($result->url);
    }

    public function testABodyLinkToTheFeedSiteBecomesTheDiscussion(): void
    {
        $feed = new Feed('https://bubbles.town/feed/votes/2');
        $body = '<p><a href="https://bubbles.town/entry/1">Open</a></p><p>Text</p>';

        $result = $this->rules()->apply($this->entry('https://other.example/x', $body), $feed);

        self::assertSame('https://bubbles.town/entry/1', $result->discussion->url);
        self::assertSame('<p>Text</p>', $result->contentHtml);
    }

    private function rules(): IncomingEntryRules
    {
        return new IncomingEntryRules(new PlatformEntryRules([new RedditEntryRule()]), new BodySiteDiscussion());
    }

    private function entry(string $url, string $body): ParsedEntryModel
    {
        return new ParsedEntryModel('g', $url, Headline::fromFeed('T'), null, null, $body, null);
    }
}
