<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Http\SubscriptionJson;
use App\Repository\SubscriptionEntryTally;
use PHPUnit\Framework\TestCase;

final class SubscriptionJsonTest extends TestCase
{
    private function subscriptionTo(Feed $feed): Subscription
    {
        $now = new \DateTimeImmutable('2026-02-03T04:05:06Z');

        return new Subscription(new User('u@example.com', $now), $feed, $now);
    }

    public function testACustomTitleWinsOverTheFeedsOwnTitle(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        $feed->setTitle('Feed title');
        $subscription = $this->subscriptionTo($feed);
        $subscription->setCustomTitle('My title');

        $json = SubscriptionJson::one($subscription);

        self::assertSame('My title', $json['title']);
        self::assertSame('My title', $json['customTitle']);
    }

    public function testFlattensAnHtmlDescriptionToPlainText(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        $feed->setDescription('<p>One</p><p>Two</p>');

        self::assertSame('One Two', SubscriptionJson::one($this->subscriptionTo($feed))['description']);
    }

    public function testCapsALongDescription(): void
    {
        // 3-byte characters, because an ASCII fixture cannot tell mb_substr() from substr(): a byte cut would keep
        // about 333 characters and a broken trailing sequence.
        $feed = new Feed('https://example.com/feed.xml');
        $feed->setDescription(str_repeat('あ', 1200));

        $description = SubscriptionJson::one($this->subscriptionTo($feed))['description'];

        self::assertIsString($description);
        self::assertSame(1000, mb_strlen($description));
        self::assertSame(str_repeat('あ', 1000), $description);
        self::assertTrue(mb_check_encoding($description, 'UTF-8'));
    }

    public function testAMissingDescriptionStaysNull(): void
    {
        $feed = new Feed('https://example.com/feed.xml');

        self::assertNull(SubscriptionJson::one($this->subscriptionTo($feed))['description']);
    }

    public function testADescriptionOfOnlyMarkupBecomesNull(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        $feed->setDescription('<p></p>');

        self::assertNull(SubscriptionJson::one($this->subscriptionTo($feed))['description']);
    }

    public function testADescriptionOfOnlyPunctuationBecomesNull(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        // Deutschlandfunk really does describe itself as a lone ">".
        $feed->setDescription('>');

        self::assertNull(SubscriptionJson::one($this->subscriptionTo($feed))['description']);
    }

    public function testADescriptionOfOneRealWordSurvives(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        $feed->setDescription('Nachrichten.');

        self::assertSame('Nachrichten.', SubscriptionJson::one($this->subscriptionTo($feed))['description']);
    }

    public function testFallsBackToTheFeedsOwnOriginWhenTheFeedPublishesNoLink(): void
    {
        // Just under half a real library publishes no channel <link>; without
        // this the intro block offers those feeds no homepage at all.
        $feed = new Feed('https://example.com/rss/all.xml');

        self::assertSame('https://example.com', SubscriptionJson::one($this->subscriptionTo($feed))['siteUrl']);
    }

    public function testPrefersTheLinkTheFeedPublishedOverTheDerivedOrigin(): void
    {
        $feed = new Feed('https://feeds.example.com/rss/all.xml');
        $feed->setSiteUrl('https://www.example.org/');

        self::assertSame('https://www.example.org/', SubscriptionJson::one($this->subscriptionTo($feed))['siteUrl']);
    }

    public function testIgnoresAPublishedLinkThatNamesNoPublicHost(): void
    {
        // ZDFheute really does publish an internal Kubernetes service name.
        $feed = new Feed('https://www.zdfheute.de/rss/zdf/nachrichten');
        $feed->setSiteUrl('https://ssi-proxy-backends.default.svc.futura-prod/rss/zdf/nachrichten');

        self::assertSame('https://www.zdfheute.de', SubscriptionJson::one($this->subscriptionTo($feed))['siteUrl']);
    }

    public function testIgnoresASingleLabelPublishedLink(): void
    {
        $feed = new Feed('https://www.example.com/feed.xml');
        $feed->setSiteUrl('http://localhost/');

        self::assertSame('https://www.example.com', SubscriptionJson::one($this->subscriptionTo($feed))['siteUrl']);
    }

    public function testIgnoresAPublishedLinkThatIsABareAddress(): void
    {
        $feed = new Feed('https://www.example.com/feed.xml');
        $feed->setSiteUrl('http://192.168.1.10/');

        self::assertSame('https://www.example.com', SubscriptionJson::one($this->subscriptionTo($feed))['siteUrl']);
    }

    public function testKeepsAPublishedLinkOnAPunycodeDomain(): void
    {
        $feed = new Feed('https://feeds.example.com/feed.xml');
        $feed->setSiteUrl('https://example.xn--p1ai/');

        self::assertSame('https://example.xn--p1ai/', SubscriptionJson::one($this->subscriptionTo($feed))['siteUrl']);
    }

    public function testIgnoresAPublishedLinkThatPointsAtTheFeedItself(): void
    {
        // Telepolis points its channel <link> at the feed document; offering it
        // as "the website" sends the reader to raw XML.
        $feed = new Feed('https://www.telepolis.de/feed.xml');
        $feed->setSiteUrl('https://www.telepolis.de/feed.xml');

        self::assertSame('https://www.telepolis.de', SubscriptionJson::one($this->subscriptionTo($feed))['siteUrl']);
    }

    public function testSendsTheFeedsLanguage(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        $feed->recordTraits($feed->getTraits()->withLanguage(FeedLanguage::French));

        self::assertSame('fr', SubscriptionJson::one($this->subscriptionTo($feed))['language']);
    }

    public function testAFeedWithoutALanguageSendsNull(): void
    {
        $json = SubscriptionJson::one($this->subscriptionTo(new Feed('https://example.com/feed.xml')));

        self::assertArrayHasKey('language', $json);
        self::assertNull($json['language']);
    }

    public function testAnOrdinaryFeedsLanguageIsEditable(): void
    {
        $json = SubscriptionJson::one($this->subscriptionTo(new Feed('https://example.com/feed.xml')));

        self::assertTrue($json['languageEditable']);
    }

    public function testAnAuthorFeedsLanguageIsNotEditable(): void
    {
        $feed = new Feed('social:bluesky:12:author:did:plc:rusty');
        $feed->setSourceFormat(SourceFormat::BLUESKY_API);

        self::assertFalse(SubscriptionJson::one($this->subscriptionTo($feed))['languageEditable']);
    }

    public function testSendsTheFeedImage(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        $feed->setImageUrl('https://example.com/logo.png');

        self::assertSame(
            'https://example.com/logo.png',
            SubscriptionJson::one($this->subscriptionTo($feed))['imageUrl'],
        );
    }

    public function testShapeUsesCustomTitleThenFeedTitleThenUrl(): void
    {
        $now = new \DateTimeImmutable('2026-02-03T04:05:06Z');
        $user = new User('u@example.com', $now);
        $feed = new Feed('https://example.com/feed.xml');
        $feed->setTitle('Example Feed');
        $feed->setSiteUrl('https://example.com');
        $feed->setFaviconUrl('https://example.com/favicon.ico');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable('2026-02-04T10:11:12Z'), 60);
        $subscription = new Subscription($user, $feed, $now);
        $tag = new Tag($user, 'news');
        $tag->setColor('#ff8800');
        $subscription->addTag($tag);

        $shape = SubscriptionJson::one($subscription);

        self::assertSame('Example Feed', $shape['title']);
        self::assertNull($shape['customTitle']);
        // The shared feed's id — the handle the client needs to scope a refresh
        // (POST /api/refresh?feedId=) to a just-added feed. Null until persisted.
        self::assertArrayHasKey('feedId', $shape);
        self::assertSame($feed->getId(), $shape['feedId']);
        self::assertSame('https://example.com/feed.xml', $shape['feedUrl']);
        self::assertSame('https://example.com', $shape['siteUrl']);
        self::assertSame('https://example.com/favicon.ico', $shape['faviconUrl']);
        self::assertSame('active', $shape['status']);
        self::assertSame('xml', $shape['sourceFormat']);
        self::assertSame('2026-02-03T04:05:06+00:00', $shape['createdAt']);
        // When the feed was last successfully fetched — powers the header's
        // "Last refreshed" hint for a single-feed selection. Null until fetched.
        self::assertSame('2026-02-04T10:11:12+00:00', $shape['lastFetchedAt']);
        self::assertSame(0, $shape['position']);
        self::assertSame(
            [[
                'id' => $tag->getId(),
                'name' => 'news',
                'color' => '#ff8800',
                'icon' => null,
                'position' => 0,
                'parentId' => null,
                'includeInAllItems' => true,
                'includeInForYou' => true,
                'includeInSavedSearches' => true,
                'includeInTrending' => true,
                'includeInYourStream' => true,
            ]],
            $shape['tags'],
        );
    }

    public function testSerialisesTheExclusionFlags(): void
    {
        $now = new \DateTimeImmutable('2026-02-03T04:05:06Z');
        $user = new User('u@example.com', $now);
        $feed = new Feed('https://example.com/feed.xml');
        $subscription = new Subscription($user, $feed, $now);
        $subscription->changeInclusions(new InclusionChange(allItems: false));
        $subscription->changeInclusions(new InclusionChange(forYou: true));

        $shape = SubscriptionJson::one($subscription);

        self::assertFalse($shape['includeInAllItems']);
        self::assertTrue($shape['includeInForYou']);
        self::assertTrue($shape['includeInSavedSearches']);
        self::assertTrue($shape['includeInTrending']);
        self::assertTrue($shape['includeInYourStream']);
    }

    public function testSerialisesASubscriptionExcludedFromTrending(): void
    {
        $now = new \DateTimeImmutable('2026-02-03T04:05:06Z');
        $user = new User('u@example.com', $now);
        $subscription = new Subscription($user, new Feed('https://example.com/feed.xml'), $now);
        $subscription->changeInclusions(new InclusionChange(trending: false));

        self::assertFalse(SubscriptionJson::one($subscription)['includeInTrending']);
    }

    public function testSerialisesASubscriptionExcludedFromYourStream(): void
    {
        $now = new \DateTimeImmutable('2026-02-03T04:05:06Z');
        $user = new User('u@example.com', $now);
        $subscription = new Subscription($user, new Feed('https://example.com/feed.xml'), $now);
        $subscription->changeInclusions(new InclusionChange(yourStream: false));

        $shape = SubscriptionJson::one($subscription);

        self::assertFalse($shape['includeInYourStream']);
        self::assertTrue($shape['includeInForYou']);
    }

    public function testSerialisesASubscriptionExcludedFromSavedSearches(): void
    {
        $now = new \DateTimeImmutable('2026-02-03T04:05:06Z');
        $user = new User('u@example.com', $now);
        $subscription = new Subscription($user, new Feed('https://example.com/feed.xml'), $now);
        $subscription->changeInclusions(new InclusionChange(savedSearches: false));

        self::assertFalse(SubscriptionJson::one($subscription)['includeInSavedSearches']);
    }

    public function testCustomTitleWinsAndFallsBackToUrl(): void
    {
        $now = new \DateTimeImmutable('2026-02-03T04:05:06Z');
        $user = new User('u@example.com', $now);
        $feed = new Feed('https://example.com/feed.xml'); // no title set
        $subscription = new Subscription($user, $feed, $now);
        $subscription->setCustomTitle('My Name');

        $shape = SubscriptionJson::one($subscription);
        self::assertSame('My Name', $shape['title']);
        self::assertSame('My Name', $shape['customTitle']);

        $subscription->setCustomTitle(null);
        $shape = SubscriptionJson::one($subscription);
        self::assertSame('https://example.com/feed.xml', $shape['title']); // url fallback
        // A never-fetched feed reports a null last-refreshed time.
        self::assertNull($shape['lastFetchedAt']);
    }

    public function testSerialisesTheHealthFields(): void
    {
        $now = new \DateTimeImmutable('2026-02-03T04:05:06Z');
        $user = new User('u@example.com', $now);
        $feed = new Feed('https://example.com/feed.xml');
        $feed->recordSuccessfulFetch(new \DateTimeImmutable('2026-01-28T09:00:00Z'), 60);
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $feed->recordFailedFetch(
                new \DateTimeImmutable('2026-02-03T04:00:00Z'),
                'https://example.com/feed.xml: HTTP 500',
                60,
            );
        }
        $subscription = new Subscription($user, $feed, $now);

        $shape = SubscriptionJson::one($subscription);

        self::assertSame('erroring', $shape['status']);
        self::assertSame('2026-01-28T09:00:00+00:00', $shape['lastSuccessfulFetchAt']);
        self::assertSame(4, $shape['consecutiveFailures']);
        self::assertSame('https://example.com/feed.xml: HTTP 500', $shape['lastErrorMessage']);
    }

    public function testHealthFieldsDefaultForANewFeed(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        $shape = SubscriptionJson::one($this->subscriptionTo($feed));

        self::assertNull($shape['lastSuccessfulFetchAt']);
        self::assertSame(0, $shape['consecutiveFailures']);
        self::assertNull($shape['lastErrorMessage']);
    }

    public function testSerialisesTheStoredNextFetchTime(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        $feed->scheduleNextFetchAt(new \DateTimeImmutable('2026-02-04T11:00:00Z'));

        self::assertSame(
            '2026-02-04T11:00:00+00:00',
            SubscriptionJson::one($this->subscriptionTo($feed))['nextFetchAt'],
        );
    }

    public function testAGoneFeedReportsANullNextFetchTime(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        $feed->scheduleNextFetchAt(new \DateTimeImmutable('2026-02-04T11:00:00Z'));
        $feed->markGone(new \DateTimeImmutable('2026-02-04T10:00:00Z'), 'HTTP 410 Gone');

        self::assertNull(SubscriptionJson::one($this->subscriptionTo($feed))['nextFetchAt']);
    }

    public function testSerialisesTheLastNewContentTime(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        $feed->recordNewEntries(new \DateTimeImmutable('2026-02-04T10:00:00Z'));

        self::assertSame(
            '2026-02-04T10:00:00+00:00',
            SubscriptionJson::one($this->subscriptionTo($feed))['lastNewContentAt'],
        );
    }

    public function testAFeedThatNeverGainedAnEntryReportsANullLastNewContentTime(): void
    {
        $feed = new Feed('https://example.com/feed.xml');

        self::assertNull(SubscriptionJson::one($this->subscriptionTo($feed))['lastNewContentAt']);
    }

    /**
     * The PATCH/move-to-tag/bulk-update endpoints call one() without counts —
     * they never change how many entries exist, so both default to 0.
     */
    public function testUnreadAndEntryCountsDefaultToZero(): void
    {
        $feed = new Feed('https://example.com/feed.xml');
        $shape = SubscriptionJson::one($this->subscriptionTo($feed));

        self::assertSame(0, $shape['unreadCount']);
        self::assertSame(0, $shape['entryCount']);
        self::assertNull($shape['newestEntryId']);
    }

    public function testNamesTheNewestEntryBesideTheCount(): void
    {
        $shape = SubscriptionJson::one(
            $this->subscriptionTo(new Feed('https://example.com/feed.xml')),
            entries: new SubscriptionEntryTally(40, 977),
        );

        self::assertSame(40, $shape['entryCount']);
        self::assertSame(977, $shape['newestEntryId']);
    }

    public function testAPrivateFeedNamesItsNetworkAccountAndKind(): void
    {
        $feed = new Feed('social:bluesky:12:list:at://did:plc:bob/app.bsky.graph.list/3l1');
        $feed->setSourceFormat(SourceFormat::BLUESKY_API);
        $feed->classifyAs(SocialNetwork::Bluesky);

        self::assertSame(
            ['network' => 'bluesky', 'accountId' => 12, 'kind' => 'list'],
            SubscriptionJson::one($this->subscriptionTo($feed))['social'],
        );
    }

    public function testAnOrdinaryFeedHasNoSocialPart(): void
    {
        $json = SubscriptionJson::one($this->subscriptionTo(new Feed('https://example.com/feed.xml')));

        self::assertNull($json['social']);
    }

    public function testAFeedStoredWithoutANetworkHasNoSocialPartWhateverItsUrl(): void
    {
        $feed = new Feed('https://bsky.app/profile/did:plc:bob/rss');

        self::assertNull(SubscriptionJson::one($this->subscriptionTo($feed))['social']);
    }

    public function testABlueskyProfileFeedIsAProfileFeedOfThatNetwork(): void
    {
        $feed = new Feed('https://bsky.app/profile/did:plc:bob/rss');
        $feed->classifyAs(SocialNetwork::Bluesky);

        self::assertSame(
            ['network' => 'bluesky', 'accountId' => null, 'kind' => 'profile'],
            SubscriptionJson::one($this->subscriptionTo($feed))['social'],
        );
    }

    public function testAMastodonProfileFeedIsAProfileFeedOfThatNetwork(): void
    {
        $feed = new Feed('https://mastodon.example/@bob.rss');
        $feed->classifyAs(SocialNetwork::Mastodon);

        self::assertSame(
            ['network' => 'mastodon', 'accountId' => null, 'kind' => 'profile'],
            SubscriptionJson::one($this->subscriptionTo($feed))['social'],
        );
    }

    public function testAPrivateFeedKeepsItsOwnSocialPartOverAProfileFeedReading(): void
    {
        $feed = new Feed('social:bluesky:12:home');
        $feed->setSourceFormat(SourceFormat::BLUESKY_API);
        $feed->classifyAs(SocialNetwork::Bluesky);

        self::assertSame('home', SubscriptionJson::one($this->subscriptionTo($feed))['social']['kind'] ?? null);
    }

    public function testAnAuthorFeedIsAProfileFeedOfItsNetwork(): void
    {
        $feed = new Feed('social:bluesky:12:author:did:plc:rusty');
        $feed->setSourceFormat(SourceFormat::BLUESKY_API);
        $feed->classifyAs(SocialNetwork::Bluesky);

        self::assertSame(
            ['network' => 'bluesky', 'accountId' => null, 'kind' => 'profile'],
            SubscriptionJson::one($this->subscriptionTo($feed))['social'],
        );
    }

    public function testAnUnrenamedSearchIsTitledByItsCurrentQuery(): void
    {
        $feed = new Feed('social:mastodon:12:search:feed reader');
        $feed->setSourceFormat(SourceFormat::MASTODON_API);
        $feed->classifyAs(SocialNetwork::Mastodon);
        $feed->setTitle('rss reader');

        $json = SubscriptionJson::one($this->subscriptionTo($feed));

        self::assertSame('feed reader', $json['title']);
        self::assertNull($json['customTitle']);
    }
}
