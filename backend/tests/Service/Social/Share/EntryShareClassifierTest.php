<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Share;

use App\Entity\Discussion;
use App\Entity\Entry;
use App\Entity\EntryMedium;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Enum\CommentsLoad;
use App\Enum\ShareKind;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use App\Service\Social\BlueskyPost\BlueskyPendingEmbed;
use App\Service\Social\Share\EntryShareClassifier;
use App\Service\Social\Share\Support\ShareAttribution;
use App\Tests\Support\ReadsFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntryShareClassifierTest extends TestCase
{
    use ReadsFixtures;

    private const string HN_SITE = 'https://news.ycombinator.com/';
    private const string HN_ITEM = 'https://news.ycombinator.com/item?id=5';
    private const string HN_BODY = '<p>Article URL: '
        . '<a href="https://ghuntley.com/unikernels/">https://ghuntley.com/unikernels/</a></p>'
        . '<p>Comments URL: '
        . '<a href="https://news.ycombinator.com/item?id&#61;5">https://news.ycombinator.com/item?id&#61;5</a></p>'
        . '<p>Points: 110</p><p># Comments: 45</p>';

    private function classified(Entry $entry): Entry
    {
        (new EntryShareClassifier(new BlueskyPendingEmbed(), new EntrySanitizer(new TrailingBlankRemover())))
            ->classify($entry);

        return $entry;
    }

    private static function entry(string $siteUrl, string $guid, ?string $url, ?string $body): Entry
    {
        $feed = new Feed('https://feeds.example/feed');
        $feed->setSiteUrl($siteUrl);
        $now = new \DateTimeImmutable('2026-10-11 09:00:00');
        $entry = new Entry($feed, $guid, $url, 'A real headline', $now, $now);
        $entry->recordText($entry->getText()->withContentHtml($body));

        return $entry;
    }

    private static function hackerNews(string $target): Entry
    {
        $entry = self::entry(self::HN_SITE, self::HN_ITEM, $target, self::HN_BODY);
        $entry->setDiscussion(Discussion::fromPageAndFeed(self::HN_ITEM, null, CommentsLoad::Manual));

        return $entry;
    }

    /** @param list<EntryMedium> $media */
    private static function post(string $body, array $media = []): Entry
    {
        $postUrl = 'https://mastodon.example/@someone/1';
        $entry = self::entry('https://mastodon.example/@someone', $postUrl, $postUrl, $body);
        $entry->setHeadline(Headline::derived('A real headline'));
        $entry->setMedia($media, []);

        return $entry;
    }

    /** @param list<EntryMedium> $media */
    private static function discussionThread(string $body, array $media = []): Entry
    {
        $entry = self::entry('https://lemmy.world/c/politics', 'https://lemmy.world/post/1', null, $body);
        $entry->setDiscussion(Discussion::platformThread('https://lemmy.world/post/1'));
        $entry->setMedia($media, []);

        return $entry;
    }

    private static function blueskyPost(string $body): Entry
    {
        $guid = 'at://did:plc:test/app.bsky.feed.post/3abc';
        $entry = self::entry('https://bsky.app/profile/someone', $guid, null, $body);
        $entry->setHeadline(Headline::derived('Post'));

        return $entry;
    }

    public function testABlueskyPostSharingNothingYetIsAProvisionalLinkUntilItsEmbedArrives(): void
    {
        $entry = self::blueskyPost('<p>Hello</p>');

        $this->classified($entry);

        self::assertSame(ShareKind::Link, $entry->getShareKind());
    }

    public function testABlueskyPostOfOverlongProseIsStillAProvisionalLink(): void
    {
        $entry = self::blueskyPost('<p>' . str_repeat('a ', EntryShareClassifier::OWN_PROSE_MAX) . '</p>');

        $this->classified($entry);

        self::assertSame(ShareKind::Link, $entry->getShareKind());
    }

    public function testABlueskyPostWithAPictureStaysMedia(): void
    {
        $entry = self::blueskyPost('<p>Sunrise.</p>');
        $entry->setMedia([new EntryMedium('https://cdn.bsky.app/a.jpg', 'image')], []);

        $this->classified($entry);

        self::assertSame(ShareKind::Media, $entry->getShareKind());
    }

    public function testAHackerNewsItemSharesItsArticleWithoutOwnText(): void
    {
        $entry = $this->classified(self::hackerNews('https://ghuntley.com/unikernels/'));

        self::assertSame(ShareKind::Link, $entry->getShareKind());
        self::assertNull($entry->getText()->getSummary());
    }

    public function testATitledShareOfAnImageFileIsMediaWithTheFileFirst(): void
    {
        $entry = self::hackerNews('https://i.example/chart.png');
        $entry->setMedia([new EntryMedium('https://cdn.example/thumb.jpg', 'image')], []);

        $this->classified($entry);

        self::assertSame(ShareKind::Media, $entry->getShareKind());
        self::assertSame('https://i.example/chart.png', $entry->getMedia()[0]->url);
        self::assertCount(2, $entry->getMedia());
    }

    public function testATitledShareOfAVideoNoBrowserPlaysIsALink(): void
    {
        $entry = $this->classified(self::hackerNews('https://x.test/clip.avi'));

        self::assertSame(ShareKind::Link, $entry->getShareKind());
    }

    public function testATitledShareOfAnImageFileAlreadyAmongItsMediaMovesItFirst(): void
    {
        $entry = self::hackerNews('https://i.example/chart.png');
        $entry->setMedia([
            new EntryMedium('https://cdn.example/thumb.jpg', 'image'),
            new EntryMedium('https://i.example/chart.png', 'image', 800, 600),
        ], []);

        $this->classified($entry);

        self::assertEquals(
            [
                new EntryMedium('https://i.example/chart.png', 'image', 800, 600),
                new EntryMedium('https://cdn.example/thumb.jpg', 'image'),
            ],
            $entry->getMedia(),
        );
    }

    public function testALinkBlogItemWithShortCommentaryKeepsItAsItsText(): void
    {
        $entry = $this->classified(self::entry(
            'https://daringfireball.net/',
            'tag:daringfireball.net,2026:/linked//6.42',
            'https://x.com/bzamayo/status/1',
            '<p>Benjamin Mayo, commenting:</p><blockquote><p>There needs to be a name for this.</p></blockquote>',
        ));

        self::assertSame(ShareKind::Link, $entry->getShareKind());
        self::assertSame(
            "Benjamin Mayo, commenting:\nThere needs to be a name for this.",
            $entry->getText()->getSummary(),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function urlTexts(): iterable
    {
        yield 'a bare domain as its own link text' => ['<a href="https://example.com">example.com</a>'];
        yield 'a bare url in the text' => ['https://example.com/bare'];
        yield 'url text that points elsewhere' => ['<a href="https://example.com/a">www.other.org/x</a>'];
    }

    #[DataProvider('urlTexts')]
    public function testLinkTextThatReadsAsAUrlIsNoOwnProse(string $urlText): void
    {
        $entry = self::hackerNews('https://ghuntley.com/unikernels/');
        $entry->recordText($entry->getText()->withContentHtml('<p>Worth reading ' . $urlText . ' today.</p>'));

        self::assertSame('Worth reading today.', $this->classified($entry)->getText()->getSummary());
    }

    public function testABareUrlDoesNotCountTowardsAPostsOwnProse(): void
    {
        $entry = $this->classified(self::post('<p>' . str_repeat('a', 480) . ' https://example.com/bare</p>'));

        self::assertSame(ShareKind::Link, $entry->getShareKind());
    }

    public function testABareDomainLinkingItsOwnPageIsASharedLink(): void
    {
        $entry = $this->classified(self::post('<p>Look: <a href="https://example.com">example.com</a></p>'));

        self::assertSame(ShareKind::Link, $entry->getShareKind());
    }

    public function testUrlTextThatPointsElsewhereIsNoSharedLink(): void
    {
        $entry = $this->classified(
            self::post('<p>Look: <a href="https://example.com/a">www.other.org/x</a></p>'),
        );

        self::assertNull($entry->getShareKind());
    }

    public function testASummaryOnlyShareIsMeasuredByItsSummaryWhichNeverExceedsTheLimit(): void
    {
        $entry = self::hackerNews('https://ghuntley.com/unikernels/');
        $entry->recordText($entry->getText()->withContentHtml(null));
        $entry->recordText($entry->getText()->withSummary(str_repeat('a', EntryShareClassifier::OWN_PROSE_MAX)));

        $this->classified($entry);

        self::assertSame(ShareKind::Link, $entry->getShareKind());
        self::assertSame(str_repeat('a', EntryShareClassifier::OWN_PROSE_MAX), $entry->getText()->getSummary());
    }

    public function testAShareWithABodyIsMeasuredByItsBodyNotItsSummary(): void
    {
        $entry = self::hackerNews('https://ghuntley.com/unikernels/');
        $entry->recordText($entry->getText()->withContentHtml('<p>Commentary.</p>'));
        $entry->recordText($entry->getText()->withSummary('A feed snippet.'));

        self::assertSame('Commentary.', $this->classified($entry)->getText()->getSummary());
    }

    public function testALinkBlogEssayIsAnArticle(): void
    {
        $entry = $this->classified(self::entry(
            'https://daringfireball.net/',
            'tag:daringfireball.net,2026:/linked//6.43',
            'https://mastodon.social/@x/1',
            '<p>' . str_repeat('Long commentary. ', 40) . '</p>',
        ));

        self::assertNull($entry->getShareKind());
        self::assertNull($entry->getText()->getSummary());
    }

    public function testASisterBrandTeaserIsAnArticle(): void
    {
        $entry = $this->classified(
            self::entry('https://www.zdfheute.de/', 'SCMS_1', 'https://www.3sat.de/a', '<p>Teaser.</p>'),
        );

        self::assertNull($entry->getShareKind());
    }

    public function testANewsTeaserWithAnImageIsAnArticle(): void
    {
        $article = 'https://www.zeit.de/a';
        $entry = self::entry('https://www.zeit.de/', $article, $article, '<p>Teaser.</p>');
        $entry->setMedia([new EntryMedium('https://img.zeit.de/a.jpg', 'image')], []);

        self::assertNull($this->classified($entry)->getShareKind());
    }

    public function testADiscussionThreadSharingALinkIsALinkShare(): void
    {
        $entry = $this->classified(
            self::discussionThread('<a href="https://news.example/a">https://news.example/a</a>'),
        );

        self::assertSame(ShareKind::Link, $entry->getShareKind());
    }

    public function testADiscussionThreadQuotingAtLengthStillSharesItsLink(): void
    {
        $body = '<a href="https://news.example/a">https://news.example/a</a>'
            . '<blockquote>' . str_repeat('word ', 160) . '</blockquote>';

        self::assertSame(ShareKind::Link, $this->classified(self::discussionThread($body))->getShareKind());
    }

    public function testADiscussionThreadWithoutALinkSharesNothing(): void
    {
        self::assertNull($this->classified(self::discussionThread('<p>Just text</p>'))->getShareKind());
    }

    public function testATextCrossPostSharesNothingThroughItsCredit(): void
    {
        $body = '<p>cross-posted from: <a href="https://lemmy.test/post/1">https://lemmy.test/post/1</a></p>'
            . '<blockquote><p>Just text</p></blockquote>';

        self::assertNull($this->classified(self::discussionThread($body))->getShareKind());
    }

    public function testADiscussionThreadWithAPictureAndNoLinkSharesNothing(): void
    {
        $entry = self::discussionThread('<p>Just text</p>', [new EntryMedium('https://img.example/a.jpg', 'image')]);

        self::assertNull($this->classified($entry)->getShareKind());
    }

    public function testARedditThreadSharesNothing(): void
    {
        $body = ' &#32; submitted by &#32; <a href="https://www.reddit.com/user/someone"> /u/someone </a> <br/>'
            . ' <span><a href="https://example.com/x.jpg">[link]</a></span> &#32; <span>'
            . '<a href="https://www.reddit.com/r/a/comments/1/t/">[comments]</a></span>';
        $entry = self::discussionThread($body, [new EntryMedium('https://example.com/x.jpg', 'image')]);

        self::assertNull($this->classified($entry)->getShareKind());
    }

    public function testAPostSharingALinkIsALinkShareWithoutATarget(): void
    {
        $entry = $this->classified(
            self::post('<p>Look: <a href="https://example.com/a">https://example.com/a</a></p>'),
        );

        self::assertSame(ShareKind::Link, $entry->getShareKind());
    }

    public function testAMastodonPostWhoseLinkTextIsSplitIntoSpansKeepsItsLinkCard(): void
    {
        $body = $this->fixture('Mastodon/discovery-week-post.html');

        self::assertSame(ShareKind::Link, $this->classified(self::post($body))->getShareKind());
    }

    public function testAPostWithAPictureAndNoLinkIsMedia(): void
    {
        $picture = new EntryMedium('https://files.example/a.jpg', 'image');
        $entry = $this->classified(self::post('<p>Sunrise.</p>', [$picture]));

        self::assertSame(ShareKind::Media, $entry->getShareKind());
    }

    public function testAPostUpToTheLimitKeepsItsCardAndALongerOneDoesNot(): void
    {
        $link = ' <a href="https://example.com/a">https://example.com/a</a>';
        $atLimit = $this->classified(self::post('<p>' . str_repeat('a', 500) . $link . '</p>'));
        $overLimit = $this->classified(self::post('<p>' . str_repeat('a', 501) . $link . '</p>'));

        self::assertSame(ShareKind::Link, $atLimit->getShareKind());
        self::assertNull($overLimit->getShareKind());
    }

    public function testABoostIsMeasuredWithoutItsBoostLine(): void
    {
        $link = ' <a href="https://example.com/a">https://example.com/a</a>';
        $boostLine = ShareAttribution::boost('@carol@mastodon.example', 'https://mastodon.example/@carol');
        $entry = $this->classified(self::post('<p>' . str_repeat('a', 500) . $link . '</p>' . $boostLine));

        self::assertSame(ShareKind::Link, $entry->getShareKind());
    }

    public function testAPostIsMeasuredInCharactersNotBytes(): void
    {
        $link = ' <a href="https://example.com/a">https://example.com/a</a>';
        $entry = $this->classified(self::post('<p>' . str_repeat('ä', 300) . $link . '</p>'));

        self::assertSame(ShareKind::Link, $entry->getShareKind());
    }

    public function testAPostHasItsBareUrlsLinked(): void
    {
        $entry = $this->classified(self::post('<p>See https://example.com/a</p>'));

        self::assertStringContainsString(
            'See <a href="https://example.com/a"',
            (string) $entry->getText()->getContentHtml(),
        );
    }

    public function testABlueskyPostAwaitingItsEmbedKeepsItsBareUrls(): void
    {
        $entry = $this->classified(self::blueskyPost('<p>See https://example.com/a</p>'));

        self::assertSame('<p>See https://example.com/a</p>', $entry->getText()->getContentHtml());
    }

    public function testAPostLeavesItsSummaryAlone(): void
    {
        $entry = self::post('<p>Look: <a href="https://example.com/a">https://example.com/a</a></p>');
        $entry->recordText($entry->getText()->withSummary('Look: https://example.com/a'));

        self::assertSame('Look: https://example.com/a', $this->classified($entry)->getText()->getSummary());
    }

    public function testAYouTubeShortIsMediaWhateverItsDescription(): void
    {
        $entry = $this->classified(self::entry(
            'https://www.youtube.com/channel/UC1',
            'yt:video:abc',
            'https://www.youtube.com/shorts/abcdefghijk',
            '<p>' . str_repeat('Description. ', 60) . '</p>',
        ));

        self::assertSame(ShareKind::Media, $entry->getShareKind());
    }

    public function testAShortsLongDescriptionIsCutToTheLimitInWholeCharacters(): void
    {
        $entry = $this->classified(self::entry(
            'https://www.youtube.com/channel/UC1',
            'yt:video:abc',
            'https://www.youtube.com/shorts/abcdefghijk',
            '<p>a' . str_repeat('ü', 600) . '</p>',
        ));

        $summary = (string) $entry->getText()->getSummary();
        self::assertTrue(mb_check_encoding($summary, 'UTF-8'));
        self::assertSame(EntryShareClassifier::OWN_PROSE_MAX, mb_strlen($summary));
    }

    public function testARegularYouTubeVideoIsAnArticle(): void
    {
        $entry = $this->classified(self::entry(
            'https://www.youtube.com/channel/UC1',
            'yt:video:abc',
            'https://www.youtube.com/watch?v=abcdefghijk',
            '<p>Description.</p>',
        ));

        self::assertNull($entry->getShareKind());
    }
}
