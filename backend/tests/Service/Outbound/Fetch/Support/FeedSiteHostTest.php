<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch\Support;

use App\Entity\Feed;
use App\Service\Outbound\Fetch\Support\FeedSiteHost;
use PHPUnit\Framework\TestCase;

final class FeedSiteHostTest extends TestCase
{
    public function testFoldsWwwAndCaseOfTheDeclaredSite(): void
    {
        $feed = new Feed('https://feeds.example/rss');
        $feed->setSiteUrl('https://WWW.Site.example/blog');

        self::assertSame('site.example', FeedSiteHost::findHost($feed));
    }

    public function testSyndicatorWithoutSiteUrlHasNoHost(): void
    {
        self::assertNull(FeedSiteHost::findHost(new Feed('https://feedburner.com/some-feed')));
    }
}
