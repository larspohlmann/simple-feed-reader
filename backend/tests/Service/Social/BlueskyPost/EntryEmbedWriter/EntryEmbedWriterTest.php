<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\BlueskyPost\EntryEmbedWriter;

use App\Entity\Entry;
use App\Entity\EntryMedium;
use App\Entity\Feed;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Enum\ShareKind;
use App\Repository\LinkCardRepository;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use App\Service\Ingestion\Ingest\EntryImageWriter;
use App\Service\Social\BlueskyPost\EntryEmbedWriter\EntryEmbedWriter;
use App\Service\Social\BlueskyPost\Model\FillOutcome;
use App\Service\Social\BlueskyPost\PostEmbedRenderer;
use App\Tests\DbTestCase;
use App\Tests\Support\Bluesky;
use App\Tests\Support\PostEnrichers;

final class EntryEmbedWriterTest extends DbTestCase
{
    private const string CARD_THUMB = 'https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:qobvnkudcv3zlaklxxjduqoi/'
        . 'bafkreie2nvxxbwowodsbtm3rksbshxxyrzr7jp6qkebllexxwjkmjs3a4y';
    private const string VIDEO = 'https://video.bsky.app/watch/did%3Aplc%3Aqobvnkudcv3zlaklxxjduqoi/'
        . 'bafkreibs4hca2whguuqvtnk4y5dahy5hvsxoygftczl4rgpxlwooqlycde/';
    private const string FULLSIZE = 'https://cdn.bsky.app/img/feed_fullsize/plain/did:plc:z72i7hdynmk6r22z27h6tvur/'
        . 'bafkreih3mb3cwnbc5kv5b2qyy24q6banms25i5ut3cbty4ej2x7vjvd6y4';
    private const string APPLES_ALT = 'An enormous pile of red apples and green apples—sweet, tart, delicious, and'
        . ' coming soon to an Apple Store near you! Keep your eye on this thread (and maybe put on a sturdy hat) to'
        . ' learn more about today\'s big drops.';
    private const string STORY_LINK = '<a href="https://example.com/story" rel="noopener noreferrer" target="_blank">'
        . 'https://example.com/story</a>';
    private const string SHORT_CARD = 'www.motherjones.com/politics/202...';
    private const string NYC_BODY = '<p>Read this <a href="https://bsky.app/hashtag/nyc" rel="noopener noreferrer"'
        . ' target="_blank">#nyc</a></p>';

    public function testALinkCardLeavesTheBodyAndIsStoredAsACard(): void
    {
        $entry = $this->entry('<p>Read this.<br />' . Bluesky::CARD . '</p>');

        self::assertSame(FillOutcome::Filled, $this->writer()->fill($entry, Bluesky::post('external')));
        $this->entityManager->flush();

        self::assertSame('<p>Read this.</p>', $entry->getText()->getContentHtml());
        self::assertSame('Read this.', $entry->getText()->getSummary());
        self::assertSame(self::CARD_THUMB, $entry->getImageUrl());
        self::assertSame([], $entry->getMedia());
        self::assertSame('Post', $entry->getTitle());
        self::assertEquals([new LinkCardContent(
            Bluesky::CARD,
            'After ICE Shooting, Progressives Want New York\'s Police Commissioner to Step Down',
            '28-year-old Oscar Belgal still has a bullet lodged in his body.',
            self::CARD_THUMB,
            'motherjones.com',
        )], $this->storedCards($entry));
    }

    public function testAPostWithALinkInItsTextAndNoEmbedBecomesALinkShareAwaitingItsCard(): void
    {
        $entry = $this->entry(
            '<p>v0.69.0 <a href="https://github.com/webx-ui/module-blog">github.com/webx-ui/mod…</a></p>',
        );

        self::assertSame(FillOutcome::AwaitingLinkCards, $this->writer()->fill($entry, self::postWithoutEmbed()));

        self::assertSame(ShareKind::Link, $entry->getShareKind());
        self::assertStringContainsString(
            '<a href="https://github.com/webx-ui/module-blog"',
            (string) $entry->getText()->getContentHtml(),
        );
        self::assertStringStartsWith('v0.69.0', (string) $entry->getText()->getSummary());
    }

    public function testABareUrlBesideAMentionIsStillLinkedAndAwaitsItsCard(): void
    {
        $text = 'Read @bob https://example.com/a';
        $entry = $this->entry('<p>' . $text . '</p>');
        $post = self::postWithFacets($text, [
            [5, 9, ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did:plc:bob']],
        ]);

        self::assertSame(FillOutcome::AwaitingLinkCards, $this->writer()->fill($entry, $post));

        self::assertSame(ShareKind::Link, $entry->getShareKind());
        $html = (string) $entry->getText()->getContentHtml();
        self::assertStringContainsString('<a href="https://bsky.app/profile/did:plc:bob"', $html);
        self::assertStringContainsString('<a href="https://example.com/a"', $html);
    }

    public function testAnRssPostWithATagAndAMentionIsStoredLinkedAndSharesNothing(): void
    {
        $text = 'Ask @bob.bsky.social about #socialspec';
        $entry = $this->entry($text);
        $post = self::postWithFacets($text, [
            [4, 20, ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did:plc:bob']],
            [27, 38, ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'socialspec']],
        ]);

        self::assertSame(FillOutcome::Unfilled, $this->writer()->fill($entry, $post));

        self::assertNull($entry->getShareKind());
        $html = (string) $entry->getText()->getContentHtml();
        self::assertStringContainsString('<a href="https://bsky.app/profile/did:plc:bob"', $html);
        self::assertStringContainsString('bob.bsky.social</a>', $html);
        self::assertStringContainsString('<a href="https://bsky.app/hashtag/socialspec"', $html);
        self::assertStringContainsString('>#socialspec</a>', $html);
    }

    public function testAnRssPostWhoseOnlyFacetIsUnusableKeepsItsBody(): void
    {
        $entry = $this->entry('<p>v0.69.0 github.com/webx-ui/mod…</p>');

        $this->writer()->fill($entry, self::postWithLinkFacet('javascript:alert(1)'));

        self::assertSame('<p>v0.69.0 github.com/webx-ui/mod…</p>', $entry->getText()->getContentHtml());
    }

    public function testABareUrlInTheTextOfAPostWithoutAnEmbedIsLinkedAndAwaitsItsCard(): void
    {
        $entry = $this->entry('<p>v0.69.0 https://github.com/webx-ui/module-blog</p>');

        self::assertSame(FillOutcome::AwaitingLinkCards, $this->writer()->fill($entry, self::postWithoutEmbed()));

        self::assertSame(ShareKind::Link, $entry->getShareKind());
        self::assertStringContainsString(
            '<a href="https://github.com/webx-ui/module-blog"',
            (string) $entry->getText()->getContentHtml(),
        );
    }

    public function testAShortenedLinkInAnRssBodyIsSharedByItsFullUrlFromThePostsFacet(): void
    {
        $entry = $this->entry('<p>v0.69.0 github.com/webx-ui/mod…</p>');

        $outcome = $this->writer()->fill($entry, self::postWithLinkFacet('https://github.com/webx-ui/module-blog'));

        self::assertSame(FillOutcome::AwaitingLinkCards, $outcome);
        self::assertSame(ShareKind::Link, $entry->getShareKind());
        self::assertStringContainsString(
            '<a href="https://github.com/webx-ui/module-blog"',
            (string) $entry->getText()->getContentHtml(),
        );
        self::assertStringContainsString('github.com/webx-ui/mod…</a>', (string) $entry->getText()->getContentHtml());
    }

    public function testALinkFacetThatIsNoWebPageSharesNothing(): void
    {
        $entry = $this->entry('<p>v0.69.0 github.com/webx-ui/mod…</p>');

        $outcome = $this->writer()->fill($entry, self::postWithLinkFacet('javascript:alert(1)'));

        self::assertSame(FillOutcome::Unfilled, $outcome);
        self::assertNull($entry->getShareKind());
    }

    public function testALinkToAnotherBlueskyPostIsNoShare(): void
    {
        $entry = $this->entry('<p>Look https://bsky.app/profile/alice.bsky.social/post/3mxjuesq6v62t</p>');

        self::assertSame(FillOutcome::Unfilled, $this->writer()->fill($entry, self::postWithoutEmbed()));

        self::assertNull($entry->getShareKind());
        self::assertSame(
            '<p>Look https://bsky.app/profile/alice.bsky.social/post/3mxjuesq6v62t</p>',
            $entry->getText()->getContentHtml(),
        );
    }

    public function testAPostWithNeitherAnEmbedNorALinkStaysUnfilledWithoutAShareKind(): void
    {
        $entry = $this->entry('<p>Just words, and a <a href="https://bsky.app/hashtag/php">#php</a> tag.</p>');

        self::assertSame(FillOutcome::Unfilled, $this->writer()->fill($entry, self::postWithoutEmbed()));

        self::assertNull($entry->getShareKind());
        self::assertSame(
            '<p>Just words, and a <a href="https://bsky.app/hashtag/php">#php</a> tag.</p>',
            $entry->getText()->getContentHtml(),
        );
    }

    public function testAnotherUrlInTheTextIsLinkedAndAwaitsItsCard(): void
    {
        $entry = $this->entry('<p>See https://example.com/other</p>');

        self::assertSame(FillOutcome::AwaitingLinkCards, $this->writer()->fill($entry, Bluesky::post('external')));

        self::assertSame(
            '<p>See <a href="https://example.com/other" rel="noopener noreferrer" target="_blank">'
            . 'https://example.com/other</a></p>',
            $entry->getText()->getContentHtml(),
        );
        self::assertSame('See https://example.com/other', $entry->getText()->getSummary());
    }

    public function testTheCardedUrlLinkedInsideTheTextNeedsNoFurtherCard(): void
    {
        $entry = $this->entry('<p>' . Bluesky::CARD . ' is worth a read.</p>');

        self::assertSame(FillOutcome::Filled, $this->writer()->fill($entry, Bluesky::post('external')));

        self::assertStringContainsString(
            '<a href="' . Bluesky::CARD . '"',
            (string) $entry->getText()->getContentHtml(),
        );
    }

    public function testAnHttpLinkCardReplacesTheTrailingUrlToo(): void
    {
        $entry = $this->entry('<p>Scores tonight.<br />http://spr.ly/6018AbCdE</p>');

        $this->writer()->fill($entry, JsonNodeModel::fromValue([
            'uri' => 'at://did:plc:a/app.bsky.feed.post/b',
            'embed' => [
                '$type' => 'app.bsky.embed.external#view',
                'external' => ['uri' => 'http://spr.ly/6018AbCdE', 'title' => 'Scores'],
            ],
        ]));
        $this->entityManager->flush();

        self::assertSame('<p>Scores tonight.</p>', $entry->getText()->getContentHtml());
        self::assertSame('Scores tonight.', $entry->getText()->getSummary());
        self::assertEquals(
            [new LinkCardContent('http://spr.ly/6018AbCdE', 'Scores', null, null, 'spr.ly')],
            $this->storedCards($entry),
        );
    }

    public function testATrackedLinkCardReplacesItsTrackedTrailingUrl(): void
    {
        $tracked = 'https://example.com/story?utm_source=bsky';
        $entry = $this->entry('<p>Read this.<br />' . $tracked . '</p>');

        $outcome = $this->writer()->fill($entry, JsonNodeModel::fromValue([
            'uri' => 'at://did:plc:a/app.bsky.feed.post/b',
            'embed' => [
                '$type' => 'app.bsky.embed.external#view',
                'external' => ['uri' => $tracked, 'title' => 'Story'],
            ],
        ]));
        $this->entityManager->flush();

        self::assertSame(FillOutcome::Filled, $outcome);
        self::assertSame('<p>Read this.</p>', $entry->getText()->getContentHtml());
        self::assertEquals(
            [new LinkCardContent('https://example.com/story', 'Story', null, null, 'example.com')],
            $this->storedCards($entry),
        );
    }

    public function testATrackedUntitledLinkAlreadyInTheTextIsNotAppendedAgain(): void
    {
        $tracked = 'https://example.com/story?utm_source=bsky';
        $entry = $this->entry('<p>Read this.<br />' . $tracked . '</p>');

        $this->writer()->fill($entry, JsonNodeModel::fromValue([
            'uri' => 'at://did:plc:a/app.bsky.feed.post/b',
            'embed' => ['$type' => 'app.bsky.embed.external#view', 'external' => ['uri' => $tracked]],
        ]));

        self::assertSame(1, substr_count((string) $entry->getText()->getContentHtml(), '<a '));
    }

    public function testAnUntitledLinkIsLinkedInTheTextAndAwaitsItsCard(): void
    {
        $entry = $this->entry('<p>Read this.<br />https://example.com/story</p>');

        self::assertSame(FillOutcome::AwaitingLinkCards, $this->writer()->fill($entry, self::untitledLinkPost()));
        $this->entityManager->flush();

        self::assertSame(
            '<p>Read this.<br />' . self::STORY_LINK . '</p>',
            $entry->getText()->getContentHtml(),
        );
        self::assertSame("Read this.\nhttps://example.com/story", $entry->getText()->getSummary());
        self::assertSame([], $this->storedCards($entry));
    }

    public function testAnUntitledLinkMissingFromTheTextIsAppendedAsALink(): void
    {
        $entry = $this->entry('<p>Read this: example.com/sto…</p>');

        self::assertSame(FillOutcome::AwaitingLinkCards, $this->writer()->fill($entry, self::untitledLinkPost()));

        self::assertSame(
            '<p>Read this: example.com/sto…</p><p>' . self::STORY_LINK . '</p>',
            $entry->getText()->getContentHtml(),
        );
        self::assertSame("Read this: example.com/sto…\nhttps://example.com/story", $entry->getText()->getSummary());
    }

    public function testAPostThatIsOnlyTheLinkLeavesNoBody(): void
    {
        $entry = $this->entry('<p>' . Bluesky::CARD . '</p>');

        $this->writer()->fill($entry, Bluesky::post('external'));

        self::assertNull($entry->getText()->getContentHtml());
        self::assertNull($entry->getText()->getSummary());
    }

    public function testAQuoteLeavesTheBodyAloneAndStoresOnlyThePostsOwnCard(): void
    {
        $entry = $this->entry('<p>Look.</p>');

        $this->writer()->fill($entry, Bluesky::post('record-with-media'));
        $this->entityManager->flush();

        self::assertSame('<p>Look.</p>', $entry->getText()->getContentHtml());
        self::assertSame(['From the IAmA community on Reddit'], $this->storedTitles($entry));
    }

    public function testAQuotePostBecomesAQuoteShareAndKeepsTheQuotesMediaOffTheEntry(): void
    {
        $entry = $this->entry('<p>Watch this.</p>');

        $this->writer()->fill($entry, Bluesky::post('quote-video'));

        self::assertSame(ShareKind::Quote, $entry->getShareKind());
        self::assertSame('video', $entry->getQuotedPost()?->media[0]->kind);
        self::assertSame([], $entry->getMedia());
        self::assertNull($entry->getImageUrl());
    }

    public function testAPostWithoutALinkCardStoresNone(): void
    {
        $entry = $this->entry('<p>Apples.</p>');

        $this->writer()->fill($entry, Bluesky::post('images'));
        $this->entityManager->flush();

        self::assertSame([], $this->storedCards($entry));
    }

    public function testAVideoAddsThePosterAsImageAndThePlaylistAsMedia(): void
    {
        $entry = $this->entry('<p>Watch.</p>');

        $this->writer()->fill($entry, Bluesky::post('video'));

        self::assertSame('<p>Watch.</p>', $entry->getText()->getContentHtml());
        self::assertSame(self::VIDEO . 'thumbnail.jpg', $entry->getImageUrl());
        self::assertSame([1080, 1920], [$entry->getImageWidth(), $entry->getImageHeight()]);
        self::assertEquals(
            [
                new EntryMedium(self::VIDEO . 'thumbnail.jpg', 'image', 1080, 1920),
                new EntryMedium(self::VIDEO . 'playlist.m3u8', 'video', 1080, 1920, self::VIDEO . 'thumbnail.jpg'),
            ],
            $entry->getMedia(),
        );
    }

    public function testAnImageTheEntryAlreadyHasIsKeptAndLeadsTheMedia(): void
    {
        $entry = $this->entry('<p>Apples.</p>');
        $entry->getImage()->storePending('https://example.com/own.jpg', 800, 600);

        $this->writer()->fill($entry, Bluesky::post('images'));

        self::assertSame('https://example.com/own.jpg', $entry->getImageUrl());
        self::assertEquals(
            [
                new EntryMedium('https://example.com/own.jpg', 'image', 800, 600),
                new EntryMedium(self::FULLSIZE, 'image', 4000, 3000, null, self::APPLES_ALT),
            ],
            $entry->getMedia(),
        );
    }

    public function testAnEmptyBodyStaysEmptyAndTheImageGoesToMediaWithNoSummary(): void
    {
        $entry = $this->entry(null);

        $this->writer()->fill($entry, Bluesky::post('images'));

        self::assertSame('', (string) $entry->getText()->getContentHtml());
        self::assertSame(self::FULLSIZE, $entry->getMedia()[0]->url ?? null);
        self::assertNull($entry->getText()->getSummary());
        self::assertSame(self::FULLSIZE, $entry->getImageUrl());
    }

    public function testTheCombinedHtmlIsSanitizedBeforeItIsStored(): void
    {
        $entry = $this->entry('<p onclick="steal()">Hi.</p><script>alert(1)</script>');

        $this->writer()->fill($entry, Bluesky::post('images'));

        $stored = (string) $entry->getText()->getContentHtml();
        self::assertSame('<p>Hi.</p>', $stored);
        self::assertStringNotContainsString('script', $stored);
        self::assertStringNotContainsString('onclick', $stored);
    }

    public function testAPostWithoutAnEmbedLeavesTheEntryAlone(): void
    {
        $entry = $this->entry('<p>Plain.</p>');
        $entry->recordText($entry->getText()->withSummary('Plain.'));

        self::assertSame(
            FillOutcome::Unfilled,
            $this->writer()->fill($entry, JsonNodeModel::fromValue(['uri' => 'at://did:plc:a/app.bsky.feed.post/b'])),
        );

        self::assertSame('<p>Plain.</p>', $entry->getText()->getContentHtml());
        self::assertSame('Plain.', $entry->getText()->getSummary());
        self::assertNull($entry->getImageUrl());
        self::assertSame([], $entry->getMedia());
    }

    public function testAnEmbedWithoutAPreviewFollowsTheBodyAsALinkToThePost(): void
    {
        $entry = $this->entry('<p>Look.</p>');

        $this->writer()->fill($entry, JsonNodeModel::fromValue([
            'uri' => 'at://did:plc:a/app.bsky.feed.post/b',
            'embed' => ['$type' => 'app.bsky.embed.unknown#view'],
        ]));

        self::assertSame(
            '<p>Look.</p><p><a href="https://bsky.app/profile/did:plc:a/post/b" rel="noopener noreferrer"'
            . ' target="_blank">View embedded content on Bluesky</a></p>',
            $entry->getText()->getContentHtml(),
        );
    }

    public function testAPostWithALinkCardSharesALink(): void
    {
        $entry = $this->entry('<p>Read this.<br />' . Bluesky::CARD . '</p>');

        $this->writer()->fill($entry, Bluesky::post('external'));

        self::assertSame(ShareKind::Link, $entry->getShareKind());
    }

    public function testAPostAwaitingItsLinkCardSharesALink(): void
    {
        $entry = $this->entry('<p>Read this.<br />https://example.com/story</p>');
        $entry->setShareKind(null);

        $this->writer()->fill($entry, self::untitledLinkPost());

        self::assertSame(ShareKind::Link, $entry->getShareKind());
    }

    public function testAPostWithOnlyImagesSharesMedia(): void
    {
        $entry = $this->entry('<p>Apples.</p>');

        $this->writer()->fill($entry, Bluesky::post('images'));

        self::assertSame(ShareKind::Media, $entry->getShareKind());
    }

    public function testAGifPostSharesTheAnimationAsMediaAndStoresNoCard(): void
    {
        $gif = 'https://static.klipy.com/ii/a15b48460c436e1e92c85ffc680932cc/dc/32/MN2h0I1i.gif?hh=237&ww=316';
        $entry = $this->entry('<p>Bravo.</p>');

        $this->writer()->fill($entry, JsonNodeModel::fromValue([
            'uri' => 'at://did:plc:qobvnkudcv3zlaklxxjduqoi/app.bsky.feed.post/3mxjuesq6v62t',
            'embed' => [
                '$type' => 'app.bsky.embed.external#view',
                'external' => [
                    'uri' => $gif,
                    'title' => 'Bravo',
                    'description' => 'ALT: Bravo',
                    'thumb' => self::CARD_THUMB,
                ],
            ],
        ]));
        $this->entityManager->flush();

        self::assertSame(ShareKind::Media, $entry->getShareKind());
        self::assertSame(self::CARD_THUMB, $entry->getImageUrl());
        self::assertEquals(
            [
                new EntryMedium(self::CARD_THUMB, 'image', 316, 237),
                new EntryMedium($gif, 'image', 316, 237, self::CARD_THUMB, 'Bravo', isAnimated: true),
            ],
            $entry->getMedia(),
        );
        self::assertSame([], $this->storedCards($entry));
    }

    public function testAPostWithOnlyTextSharesNothing(): void
    {
        $entry = $this->entry('<p>Plain.</p>');

        $entry->setShareKind(ShareKind::Link);

        $this->writer()->fill($entry, Bluesky::post('starter-pack'));

        self::assertNull($entry->getShareKind());
    }

    public function testAnImagePostLinksItsTagsAndStaysAMediaShare(): void
    {
        $text = 'Apple event #apple';
        $entry = $this->entry($text);
        $post = self::fixturePostWithFacets('images', $text, [
            [12, 18, ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'apple']],
        ]);

        self::assertSame(FillOutcome::Filled, $this->writer()->fill($entry, $post));

        self::assertSame(ShareKind::Media, $entry->getShareKind());
        self::assertStringContainsString(
            '<a href="https://bsky.app/hashtag/apple"',
            (string) $entry->getText()->getContentHtml(),
        );
    }

    public function testAQuotePostLinksItsTagsAndStaysAQuoteShare(): void
    {
        $text = 'Apple event #apple';
        $entry = $this->entry($text);
        $post = self::fixturePostWithFacets('record', $text, [
            [12, 18, ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'apple']],
        ]);

        $this->writer()->fill($entry, $post);

        self::assertSame(ShareKind::Quote, $entry->getShareKind());
        self::assertStringContainsString(
            '<a href="https://bsky.app/hashtag/apple"',
            (string) $entry->getText()->getContentHtml(),
        );
    }

    public function testAPostWhoseOnlyFacetLinksTheCardKeepsItsRssBody(): void
    {
        $text = 'Read this. ' . self::SHORT_CARD;
        $entry = $this->entry('<p>Read this.<br />' . Bluesky::CARD . '</p>');
        $post = self::fixturePostWithFacets('external', $text, [
            [11, \strlen($text), ['$type' => 'app.bsky.richtext.facet#link', 'uri' => Bluesky::CARD]],
        ]);

        self::assertSame(FillOutcome::Filled, $this->writer()->fill($entry, $post));

        self::assertSame('<p>Read this.</p>', $entry->getText()->getContentHtml());
    }

    public function testATrailingCardedLinkFacetLeavesTheBodyBesideALinkedTag(): void
    {
        $entry = $this->entry('<p>Read this #nyc ' . Bluesky::CARD . '</p>');

        $outcome = $this->writer()->fill($entry, self::cardPostWithTag('Read this #nyc ', '', Bluesky::CARD));

        self::assertSame(FillOutcome::Filled, $outcome);
        self::assertSame(self::NYC_BODY, $entry->getText()->getContentHtml());
        self::assertSame('Read this #nyc', $entry->getText()->getSummary());
    }

    public function testATrackedTrailingCardedLinkFacetLeavesTheBodyToo(): void
    {
        $tracked = Bluesky::CARD . '?utm_source=bsky';
        $entry = $this->entry('<p>Read this #nyc ' . $tracked . '</p>');

        $outcome = $this->writer()->fill($entry, self::cardPostWithTag('Read this #nyc ', '', $tracked));

        self::assertSame(FillOutcome::Filled, $outcome);
        self::assertSame(self::NYC_BODY, $entry->getText()->getContentHtml());
        self::assertSame('Read this #nyc', $entry->getText()->getSummary());
    }

    public function testACardedLinkFacetInsideTheTextLinksTheCardUrl(): void
    {
        $entry = $this->entry('<p>Read ' . Bluesky::CARD . ' on #nyc</p>');

        $outcome = $this->writer()->fill($entry, self::cardPostWithTag('Read ', ' on #nyc', Bluesky::CARD));

        self::assertSame(FillOutcome::Filled, $outcome);
        $html = (string) $entry->getText()->getContentHtml();
        self::assertStringContainsString('<a href="' . Bluesky::CARD . '"', $html);
        self::assertStringContainsString('<a href="https://bsky.app/hashtag/nyc"', $html);
    }

    public function testAMentionInACardPostIsLinked(): void
    {
        $text = 'Ask @bob.bsky.social ' . self::SHORT_CARD;
        $entry = $this->entry('<p>Ask @bob.bsky.social ' . Bluesky::CARD . '</p>');
        $post = self::fixturePostWithFacets('external', $text, [
            [4, 20, ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did:plc:bob']],
            [21, \strlen($text), ['$type' => 'app.bsky.richtext.facet#link', 'uri' => Bluesky::CARD]],
        ]);

        self::assertSame(FillOutcome::Filled, $this->writer()->fill($entry, $post));

        $html = (string) $entry->getText()->getContentHtml();
        self::assertStringContainsString('<a href="https://bsky.app/profile/did:plc:bob"', $html);
        self::assertStringContainsString('bob.bsky.social</a></p>', $html);
        self::assertStringNotContainsString(Bluesky::CARD, $html);
    }

    public function testAnUntitledLinkFacetIsLinkedByItsFullUrlAndNotAppendedAgain(): void
    {
        $text = 'Read this: example.com/sto…';
        $entry = $this->entry('<p>' . $text . '</p>');
        $view = self::untitledLinkView();
        $view['record'] = ['text' => $text, 'facets' => self::facetNodes([
            [11, \strlen($text), ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://example.com/story']],
        ])];
        $post = JsonNodeModel::fromValue($view);

        self::assertSame(FillOutcome::AwaitingLinkCards, $this->writer()->fill($entry, $post));

        self::assertSame(
            '<p>Read this: <a href="https://example.com/story" rel="noopener noreferrer" target="_blank">'
            . 'example.com/sto…</a></p>',
            $entry->getText()->getContentHtml(),
        );
    }

    /** The record text spells the card URL shortened, as Bluesky does; the RSS body spells it in full. */
    private static function cardPostWithTag(string $before, string $after, string $facetUri): JsonNodeModel
    {
        $text = $before . self::SHORT_CARD . $after;
        $tagStart = strpos($text, '#nyc');
        self::assertIsInt($tagStart);
        $linkStart = \strlen($before);

        return self::fixturePostWithFacets('external', $text, [
            [$tagStart, $tagStart + 4, ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'nyc']],
            [$linkStart, $linkStart + \strlen(self::SHORT_CARD), [
                '$type' => 'app.bsky.richtext.facet#link',
                'uri' => $facetUri,
            ]],
        ]);
    }

    /** @param list<array{int, int, array<string, string>}> $facets */
    private static function fixturePostWithFacets(string $fixture, string $text, array $facets): JsonNodeModel
    {
        $answer = json_decode(Bluesky::fixture($fixture), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertIsArray($answer['posts']);
        $post = $answer['posts'][0];
        self::assertIsArray($post);
        self::assertIsArray($post['record']);
        $post['record']['text'] = $text;
        $post['record']['facets'] = self::facetNodes($facets);

        return JsonNodeModel::fromValue($post);
    }

    /**
     * @param list<array{int, int, array<string, string>}> $facets
     *
     * @return list<array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}>
     */
    private static function facetNodes(array $facets): array
    {
        return array_map(static fn (array $facet): array => [
            'index' => ['byteStart' => $facet[0], 'byteEnd' => $facet[1]],
            'features' => [$facet[2]],
        ], $facets);
    }

    /** @return array<string, mixed> */
    private static function untitledLinkView(): array
    {
        return Bluesky::untitledLinkView('at://did:plc:a/app.bsky.feed.post/b');
    }

    private static function untitledLinkPost(): JsonNodeModel
    {
        return JsonNodeModel::fromValue(self::untitledLinkView());
    }

    /** @param list<array{int, int, array<string, string>}> $facets */
    private static function postWithFacets(string $text, array $facets): JsonNodeModel
    {
        return JsonNodeModel::fromValue([
            'uri' => 'at://did:plc:qobvnkudcv3zlaklxxjduqoi/app.bsky.feed.post/3mxjuesq6v62t',
            'record' => [
                'text' => $text,
                'facets' => self::facetNodes($facets),
            ],
        ]);
    }

    private static function postWithLinkFacet(string $uri): JsonNodeModel
    {
        $text = 'v0.69.0 github.com/webx-ui/mod…';

        return JsonNodeModel::fromValue([
            'uri' => 'at://did:plc:qobvnkudcv3zlaklxxjduqoi/app.bsky.feed.post/3mxjuesq6v62t',
            'record' => [
                'text' => $text,
                'facets' => self::facetNodes([
                    [8, \strlen($text), ['$type' => 'app.bsky.richtext.facet#link', 'uri' => $uri]],
                ]),
            ],
        ]);
    }

    private static function postWithoutEmbed(): JsonNodeModel
    {
        return JsonNodeModel::fromValue(
            ['uri' => 'at://did:plc:qobvnkudcv3zlaklxxjduqoi/app.bsky.feed.post/3mxjuesq6v62t'],
        );
    }

    private function entry(?string $contentHtml): Entry
    {
        $feed = new Feed('https://bsky.app/profile/motherjones.com/rss');
        $this->entityManager->persist($feed);
        $entry = new Entry(
            $feed,
            'at://did:plc:qobvnkudcv3zlaklxxjduqoi/app.bsky.feed.post/3mxjuesq6v62t',
            null,
            'Post',
            new \DateTimeImmutable('2026-10-10 12:00:00'),
            new \DateTimeImmutable('2026-10-10 12:00:00'),
        );
        $entry->recordText($entry->getText()->withContentHtml($contentHtml));
        $entry->getImage()->storePending(null, null, null);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    /** @return list<LinkCardContent> */
    private function storedCards(Entry $entry): array
    {
        $this->entityManager->clear();

        return $this->linkCards()->contentsByEntryIds([$entry->requireId()])[$entry->requireId()] ?? [];
    }

    /** @return list<string> */
    private function storedTitles(Entry $entry): array
    {
        return array_map(static fn (LinkCardContent $card): string => $card->title, $this->storedCards($entry));
    }

    private function linkCards(): LinkCardRepository
    {
        /** @var LinkCardRepository $linkCards */
        $linkCards = $this->entityManager->getRepository(LinkCard::class);

        return $linkCards;
    }

    private function writer(): EntryEmbedWriter
    {
        return new EntryEmbedWriter(
            new PostEmbedRenderer(),
            new EntrySanitizer(new TrailingBlankRemover()),
            new EntryImageWriter(),
            PostEnrichers::entryLinks($this->entityManager),
        );
    }
}
