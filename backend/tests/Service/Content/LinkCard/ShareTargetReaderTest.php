<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\LinkCard;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Entity\QuotedPostContent;
use App\Entity\SharedLink;
use App\Service\Content\LinkCard\PostedUrlCheck;
use App\Service\Content\LinkCard\ShareTargetReader;
use App\Service\Social\Share\Model\ShareFetchPlanModel;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\StubFederatedLinkSource;
use App\Tests\Support\StubPageCardReader;
use App\Tests\Support\StubQuotedPostSource;
use PHPUnit\Framework\TestCase;

final class ShareTargetReaderTest extends TestCase
{
    private const string QUOTED = 'https://m.example/@b/9';
    private const string PAGE = 'https://news.example/a';
    private const string OBJECT = 'https://lemmy.example/post/1';
    private const string LINKED = 'https://github.com/a/b';

    private StubPageCardReader $pages;

    protected function setUp(): void
    {
        $this->pages = new StubPageCardReader();
    }

    public function testTheQuotedPostIsReadAsAPostAndNotAsAPage(): void
    {
        $source = new StubQuotedPostSource([self::QUOTED => self::quote()]);

        $cards = $this->reader($source)->findEntryCards(
            self::entry(self::bodyQuoting(self::QUOTED)),
            [],
            new ShareFetchPlanModel([self::QUOTED, self::PAGE]),
        );

        self::assertSame(self::QUOTED, $cards->quoted?->address);
        self::assertSame([self::PAGE], $this->pages->readUrls());
    }

    public function testATrackedQuoteLineStillQuotesItsTrackingFreeTarget(): void
    {
        $source = new StubQuotedPostSource([self::QUOTED => self::quote()]);

        $cards = $this->reader($source)->findEntryCards(
            self::entry(self::bodyQuoting(self::QUOTED . '?utm_source=mastodon')),
            [],
            new ShareFetchPlanModel([self::QUOTED, self::PAGE]),
        );

        self::assertSame(self::QUOTED, $cards->quoted?->address);
        self::assertSame([self::PAGE], $this->pages->readUrls());
    }

    public function testAPostedFormIsReadBesideItsTrackingFreeUrl(): void
    {
        $cards = $this->reader(new StubQuotedPostSource())->findEntryCards(
            self::entry('<p><a href="' . self::PAGE . '">a</a></p>'),
            [],
            new ShareFetchPlanModel([self::PAGE], [self::PAGE => self::PAGE . '?cmp=rss']),
        );

        self::assertSame([self::PAGE, self::PAGE . '?cmp=rss'], $this->pages->readUrls());
        self::assertSame(self::PAGE, $cards->pageCards[0]->card?->url);
    }

    public function testAQuoteTheSourceCannotReadFallsBackToALinkCard(): void
    {
        $source = new StubQuotedPostSource();

        $cards = $this->reader($source)->findEntryCards(
            self::entry(self::bodyQuoting(self::QUOTED)),
            [],
            new ShareFetchPlanModel([self::QUOTED, self::PAGE]),
        );

        self::assertNull($cards->quoted);
        self::assertSame([self::QUOTED, self::PAGE], $this->pages->readUrls());
    }

    public function testAQuoteTheSourceCannotReadIsLoggedWithItsAddress(): void
    {
        $logger = new RecordingLogger();
        $reader = new ShareTargetReader(
            $this->pages,
            new StubQuotedPostSource(),
            new PostedUrlCheck($this->pages, $logger),
            new StubFederatedLinkSource(),
            $logger,
        );

        $reader->findEntryCards(
            self::entry(self::bodyQuoting(self::QUOTED)),
            [],
            new ShareFetchPlanModel([self::QUOTED]),
        );

        self::assertCount(1, $logger->records);
        self::assertSame(self::QUOTED, $logger->records[0]['context']['url']);
    }

    public function testAQuoteTargetAlreadyCardedIsNotAskedFor(): void
    {
        $source = new StubQuotedPostSource([self::QUOTED => self::quote()]);

        $cards = $this->reader($source)->findEntryCards(
            self::entry(self::bodyQuoting(self::QUOTED)),
            [],
            new ShareFetchPlanModel([self::PAGE]),
        );

        self::assertNull($cards->quoted);
        self::assertSame([], $source->asked);
    }

    public function testABodyWithoutAQuoteLineAsksNoSource(): void
    {
        $source = new StubQuotedPostSource([self::QUOTED => self::quote()]);

        $cards = $this->reader($source)->findEntryCards(
            self::entry('<p>Wow <a href="' . self::QUOTED . '">there</a></p>'),
            [],
            new ShareFetchPlanModel([self::QUOTED]),
        );

        self::assertNull($cards->quoted);
        self::assertSame([], $source->asked);
    }

    public function testASelfLinkIsCardedByThePageItsObjectLinksTo(): void
    {
        $cards = $this->reader(
            new StubQuotedPostSource(),
            new StubFederatedLinkSource([self::OBJECT => self::LINKED]),
        )->findEntryCards(
            self::entry('<p>Look</p>'),
            [],
            new ShareFetchPlanModel([self::OBJECT], [], [], [self::OBJECT]),
        );

        self::assertSame([self::LINKED], $this->pages->readUrls());
        self::assertCount(1, $cards->pageCards);
        self::assertSame(self::LINKED, $cards->pageCards[0]->card?->url);
    }

    public function testASelfLinkWhoseObjectNamesNoLinkIsReadAsAPage(): void
    {
        $this->reader(new StubQuotedPostSource())->findEntryCards(
            self::entry('<p>Look</p>'),
            [],
            new ShareFetchPlanModel([self::OBJECT], [], [], [self::OBJECT]),
        );

        self::assertSame([self::OBJECT], $this->pages->readUrls());
    }

    public function testAnOrdinaryLinkNeverAsksForAnObject(): void
    {
        $federatedLinks = new StubFederatedLinkSource([self::PAGE => self::LINKED]);

        $this->reader(new StubQuotedPostSource(), $federatedLinks)->findEntryCards(
            self::entry('<p>Look</p>'),
            [],
            new ShareFetchPlanModel([self::PAGE]),
        );

        self::assertSame([], $federatedLinks->askedUrls());
        self::assertSame([self::PAGE], $this->pages->readUrls());
    }

    public function testASelfLinkWhoseObjectLinksAnotherPlannedLinkGetsNoCardOfItsOwn(): void
    {
        $cards = $this->reader(
            new StubQuotedPostSource(),
            new StubFederatedLinkSource([self::OBJECT => self::LINKED]),
        )->findEntryCards(
            self::entry('<p>Look</p>'),
            [],
            new ShareFetchPlanModel([self::OBJECT, self::LINKED], [], [], [self::OBJECT]),
        );

        self::assertSame([self::LINKED], $this->pages->readUrls());
        self::assertCount(1, $cards->pageCards);
    }

    public function testASelfLinkWhoseObjectLinksAPageTheEntryHasACardForIsNotRead(): void
    {
        $cards = $this->reader(
            new StubQuotedPostSource(),
            new StubFederatedLinkSource([self::OBJECT => self::LINKED . '?utm_source=lemmy']),
        )->findEntryCards(
            self::entry('<p>Look</p>'),
            [new LinkCardContent(self::LINKED, 'Stored', null, null, 'github.com')],
            new ShareFetchPlanModel([self::OBJECT], [], [], [self::OBJECT]),
        );

        self::assertSame([], $this->pages->readUrls());
        self::assertSame([], $cards->pageCards);
    }

    public function testATrackedLinkedPageIsReadWithoutItsTrackers(): void
    {
        $this->reader(
            new StubQuotedPostSource(),
            new StubFederatedLinkSource([self::OBJECT => self::LINKED . '?utm_source=lemmy']),
        )->findEntryCards(
            self::entry('<p>Look</p>'),
            [],
            new ShareFetchPlanModel([self::OBJECT], [], [], [self::OBJECT]),
        );

        self::assertSame([self::LINKED], $this->pages->readUrls());
    }

    public function testASelfLinkWhoseObjectNamesNoLinkTakesItsFallbackWithoutARead(): void
    {
        $plan = new ShareFetchPlanModel([self::OBJECT], [], [], [self::OBJECT])
            ->withFallbacks([self::OBJECT => self::sharedLink(self::OBJECT)]);

        $cards = $this->reader(new StubQuotedPostSource())->findEntryCards(self::entry('<p>Look</p>'), [], $plan);

        self::assertSame([], $this->pages->readUrls());
        self::assertSame('Network card', $cards->pageCards[0]->card?->title);
    }

    public function testALinkedPageThatCannotBeReadGivesNoCardAndIsLoggedByItsOwnUrl(): void
    {
        $linked = 'https://github.com/missing';
        $logger = new RecordingLogger();

        $cards = $this->reader(
            new StubQuotedPostSource(),
            new StubFederatedLinkSource([self::OBJECT => $linked]),
            $logger,
        )->findEntryCards(
            self::entry('<p>Look</p>'),
            [],
            new ShareFetchPlanModel([self::OBJECT], [], [], [self::OBJECT])
                ->withFallbacks([self::OBJECT => self::sharedLink(self::OBJECT)]),
        );

        self::assertSame([], $cards->pageCards);
        self::assertSame($linked, $logger->records[0]['context']['url']);
    }

    public function testASelfLinkWithAPostedFormStillAsksItsObject(): void
    {
        $federatedLinks = new StubFederatedLinkSource([self::OBJECT => self::LINKED]);

        $this->reader(new StubQuotedPostSource(), $federatedLinks)->findEntryCards(
            self::entry('<p>Look</p>'),
            [],
            new ShareFetchPlanModel([self::OBJECT], [self::OBJECT => self::OBJECT . '?ref=x'], [], [self::OBJECT]),
        );

        self::assertSame([self::OBJECT], $federatedLinks->askedUrls());
        self::assertSame([self::LINKED], $this->pages->readUrls());
    }

    private function reader(
        StubQuotedPostSource $source,
        StubFederatedLinkSource $federatedLinks = new StubFederatedLinkSource(),
        RecordingLogger $logger = new RecordingLogger(),
    ): ShareTargetReader {
        return new ShareTargetReader(
            $this->pages,
            $source,
            new PostedUrlCheck($this->pages, new RecordingLogger()),
            $federatedLinks,
            $logger,
        );
    }

    private static function bodyQuoting(string $target): string
    {
        return '<p>Wow</p><p>RE: <a href="' . $target . '">…</a></p><p><a href="' . self::PAGE . '">a</a></p>';
    }

    private static function entry(string $contentHtml): Entry
    {
        $now = new \DateTimeImmutable('2026-10-11 12:00:00');
        $entry = new Entry(new Feed('https://m.example/@b.rss'), 'guid-1', null, 'Post', $now, $now);
        $entry->recordText($entry->getText()->withContentHtml($contentHtml));

        return $entry;
    }

    private static function sharedLink(string $url): SharedLink
    {
        return new SharedLink(
            'hash',
            new LinkCardContent($url, 'Network card', null, null, 'lemmy.example'),
            null,
            new \DateTimeImmutable('2026-10-11 12:00:00'),
        );
    }

    private static function quote(): QuotedPostContent
    {
        return new QuotedPostContent(self::QUOTED, 'Bea', 'bea@m.example', null, null, 'Words', [], null);
    }
}
