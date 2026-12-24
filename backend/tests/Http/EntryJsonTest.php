<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\Discussion;
use App\Entity\DiscussionCounts;
use App\Entity\Entry;
use App\Entity\EntryAttachment;
use App\Entity\EntryAuthor;
use App\Entity\EntryMedium;
use App\Entity\EntryOrigin;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Entity\ImageRendition;
use App\Entity\LinkCardContent;
use App\Entity\PostCommunity;
use App\Entity\QuotedPostContent;
use App\Enum\CanonicalItemKind;
use App\Enum\CommentsLoad;
use App\Enum\ShareKind;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Enum\VoteScore;
use App\Repository\EntryListRow;
use App\Repository\EntryListRowDiscussion;
use App\Repository\EntryListRowEnrichment;
use App\Repository\EntryListRowGroupings;
use App\Repository\EntryListRowLemmy;
use App\Repository\EntryListRowMarks;
use App\Repository\EntryListRowSocial;
use App\Repository\EntryListRowStory;
use App\Repository\EntryListRowSubscription;
use App\Service\Content\Chapter\Model\ServedChaptersModel;
use App\Service\Social\Social\Model\ThreadPostModel;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\JsonMappers;
use PHPUnit\Framework\TestCase;

final class EntryJsonTest extends TestCase
{
    use AssignsEntityIds;

    private const string LEMMY_POST = 'https://lemmy.world/post/9';
    private const array STATE_KEYS = [
        'isFavorite', 'isKept', 'keptAt', 'isLiked', 'isShared', 'savedSearches', 'labels', 'story', 'social',
        'myVote', 'isOwnLemmyPost', 'score', 'likeCount', 'commentCount',
    ];
    private const string HOME_POST = 'https://home.example/post/42';

    public function testEmitsMediaAndAttachmentsAsStructuredArrays(): void
    {
        $entry = new Entry(
            new Feed('https://example.com/feed'),
            'guid',
            'https://example.com/ep',
            'Episode',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
        $entry->getImage()->storePending('https://i/lead.jpg', 800, 600);
        $entry->setMedia(
            [new EntryMedium('https://i/lead.jpg', 'image', 800, 600)],
            [new EntryAttachment('https://cdn/ep.mp3', 'audio/mpeg', 3723)],
        );

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame(
            [['url' => 'https://i/lead.jpg', 'kind' => 'image', 'width' => 800, 'height' => 600]],
            $json['media'],
        );
        self::assertSame(
            [['url' => 'https://cdn/ep.mp3', 'mimeType' => 'audio/mpeg', 'durationInSeconds' => 3723]],
            $json['attachments'],
        );
    }

    public function testEmitsEmptyMediaListsWhenTheEntryHasNone(): void
    {
        $entry = new Entry(
            new Feed('https://example.com/feed'),
            'guid',
            null,
            'Plain',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame([], $json['media']);
        self::assertSame([], $json['attachments']);
        self::assertSame([], $json['imageRenditions']);
    }

    public function testEmitsTheStoredImageRenditions(): void
    {
        $entry = new Entry(
            new Feed('https://example.com/feed'),
            'guid',
            'https://example.com/a',
            'Article',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
        $entry->getImage()->storePending('https://i/lead-1024.jpg', 1024, 683);
        $entry->getImage()->storeRenditions([
            new ImageRendition('https://i/lead-300.jpg', 300),
            new ImageRendition('https://i/lead-1024.jpg', 1024),
        ]);

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame(
            [
                ['url' => 'https://i/lead-300.jpg', 'width' => 300],
                ['url' => 'https://i/lead-1024.jpg', 'width' => 1024],
            ],
            $json['imageRenditions'],
        );
    }

    public function testEmitsNoRenditionsThatCannotReachTheLeadImage(): void
    {
        $entry = new Entry(
            new Feed('https://example.com/feed'),
            'guid',
            'https://example.com/a',
            'Article',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
        $entry->getImage()->storePending('https://i/lead.jpg', null, null);
        $entry->getImage()->storeRenditions([
            new ImageRendition('https://i/lead-100x100.jpg', 100),
            new ImageRendition('https://i/lead-150x150.jpg', 150),
        ]);

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame([], $json['imageRenditions']);
    }

    public function testEmitsDuplicatesAsFlattenedEntryJson(): void
    {
        $sibling = new Entry(
            new Feed('https://example.com/other-feed'),
            'sibling-guid',
            'https://example.com/dup',
            'Sibling',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
        $entry = new Entry(
            new Feed('https://example.com/feed'),
            'guid',
            'https://example.com/dup',
            'Survivor',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
        $row = $this->row($entry)->withDuplicates([$this->row($sibling)]);

        $json = JsonMappers::entryJson()->listRow($row);

        self::assertCount(1, $json['duplicates']);
        self::assertSame($sibling->getId(), $json['duplicates'][0]['id']);
        self::assertSame('Sibling', $json['duplicates'][0]['title']);
        self::assertSame([], $json['duplicates'][0]['duplicates']);
    }

    public function testARowWithoutFoldedSharesEmitsAnEmptyList(): void
    {
        $json = JsonMappers::entryJson()->listRow($this->row($this->entryTitled('Alone')));

        self::assertSame([], $json['foldedShares']);
    }

    public function testEmitsFoldedSharesAsListShapedRows(): void
    {
        $share = $this->entryTitled('Post');
        $row = $this->row($this->entryTitled('Article'))->withFoldedShares([$this->row($share)]);

        $json = JsonMappers::entryJson()->listRow($row);

        self::assertSame([$share->getId()], array_column($json['foldedShares'], 'id'));
        self::assertSame('Post', $json['foldedShares'][0]['title']);
        self::assertSame([], $json['foldedShares'][0]['foldedShares']);
    }

    public function testFlagsAnEntryWhoseTitleWasDerivedFromItsText(): void
    {
        $derived = $this->entryTitled('Derived');
        $derived->setHeadline(Headline::derived('Derived'));

        self::assertTrue(JsonMappers::entryJson()->listRow($this->row($derived))['titleDerived']);
        $json = JsonMappers::entryJson()->listRow($this->row($this->entryTitled('Ordinary')));

        self::assertFalse($json['titleDerived']);
    }

    public function testSendsTheShareKind(): void
    {
        $shared = $this->entryTitled('Shared');
        $shared->setShareKind(ShareKind::Link);

        self::assertSame('link', JsonMappers::entryJson()->listRow($this->row($shared))['share']);
        self::assertNull(JsonMappers::entryJson()->listRow($this->row($this->entryTitled('Ordinary')))['share']);
    }

    public function testAQuoteEntrySendsItsQuotedPostOnListAndCompletedRows(): void
    {
        $quoting = $this->entryTitled('Quoting');
        $quoting->shareQuotedPost(new QuotedPostContent(
            'https://bsky.app/profile/q/post/3k',
            'Quoted Person',
            'quoted.bsky.social',
            null,
            null,
            'text',
            [],
            null,
        ), null);

        self::assertSame('quote', JsonMappers::entryJson()->completed($this->row($quoting))['share']);
        $quote = JsonMappers::entryJson()->listRow($this->row($quoting))['quote'];
        self::assertNotNull($quote);
        self::assertSame('quoted.bsky.social', $quote['authorHandle']);
        self::assertNull(JsonMappers::entryJson()->listRow($this->row($this->entryTitled('Ordinary')))['quote']);
    }

    public function testACardCarriesTheTokenThatOpensItInTheReader(): void
    {
        $card = new LinkCardContent('https://i.example/chart', 'Chart', null, null, 'i.example');
        $row = $this->row($this->entryTitled('Carded'), new EntryListRowEnrichment(linkCards: [$card]));

        self::assertSame(
            [
                'url' => 'https://i.example/chart',
                'title' => 'Chart',
                'description' => null,
                'imageUrl' => null,
                'siteName' => 'i.example',
                'readerToken' => JsonMappers::readerToken('https://i.example/chart'),
            ],
            JsonMappers::entryJson()->listRow($row)['linkCards'][0],
        );
    }

    public function testARowCarriesItsThreadWithEachRepliesSignedCard(): void
    {
        $card = new LinkCardContent('https://m.example/a', 'A', null, null, 'm.example');
        $post = new ThreadPostModel(
            'https://x/2',
            new \DateTimeImmutable('2026-10-17T08:15:31Z'),
            '<p>Second &amp; last</p>',
            [],
            $card,
        );
        $row = $this->row($this->entryTitled('Root'), new EntryListRowEnrichment(threadPosts: [$post]));

        $thread = JsonMappers::entryJson()->listRow($row)['thread'];

        self::assertSame(
            ['url', 'publishedAt', 'html', 'text', 'media', 'linkCard'],
            array_keys($thread[0]),
        );
        self::assertSame('https://x/2', $thread[0]['url']);
        self::assertSame('2026-10-17T08:15:31+00:00', $thread[0]['publishedAt']);
        self::assertSame('Second & last', $thread[0]['text']);
        self::assertSame(
            JsonMappers::readerToken('https://m.example/a'),
            $thread[0]['linkCard']['readerToken'] ?? null,
        );
        self::assertSame($thread, JsonMappers::entryJson()->completed($row)['thread']);
    }

    public function testARowWithoutAThreadHasAnEmptyOne(): void
    {
        $json = JsonMappers::entryJson()->listRow($this->row($this->entryTitled('Plain')));

        self::assertSame([], $json['thread']);
        self::assertSame(1, $json['threadLength']);
    }

    public function testTheThreadLengthCountsTheRepliesNotFolded(): void
    {
        $entry = $this->entryTitled('Root');
        $entry->selectDiscussionCounts()->recordSelfReplyCount(6);
        $post = new ThreadPostModel('https://x/2', null, '<p>two</p>', [], null);
        $row = $this->row($entry, new EntryListRowEnrichment(threadPosts: [$post]));

        self::assertSame(7, JsonMappers::entryJson()->completed($row)['threadLength']);
    }

    public function testACompletedRowCarriesOnlyWhatACompletionCanChange(): void
    {
        $shared = $this->entryTitled('Shared');
        $shared->setShareKind(ShareKind::Media);

        $card = new LinkCardContent('https://i.example/chart', 'Chart', null, null, 'i.example');
        $row = $this->row($shared, new EntryListRowEnrichment(linkCards: [$card]));

        $json = JsonMappers::entryJson()->completed($row);

        self::assertSame(
            [
                'id', 'pending', 'summary', 'excerpt', 'imageUrl', 'imageWidth', 'imageHeight',
                'imageRenditions', 'media', 'linkCards', 'thread', 'threadLength', 'share', 'quote',
            ],
            array_keys($json),
        );
        self::assertSame('media', $json['share']);
        self::assertSame(
            [[
                'url' => 'https://i.example/chart',
                'title' => 'Chart',
                'description' => null,
                'imageUrl' => null,
                'siteName' => 'i.example',
                'readerToken' => JsonMappers::readerToken('https://i.example/chart'),
            ]],
            $json['linkCards'],
        );
    }

    public function testAShareWithoutOwnTextHasNoExcerptFromItsBody(): void
    {
        $shared = $this->entryTitled('Shared');
        $shared->recordText($shared->getText()->withSummary(null));
        $shared->recordText($shared->getText()->withContentHtml('<p>Article URL: https://example.com/story</p>'));
        $shared->setShareKind(ShareKind::Link);

        self::assertSame('', JsonMappers::entryJson()->listRow($this->row($shared))['excerpt']);
    }

    public function testListRowHasNoContentHtmlAndCarriesAnExcerpt(): void
    {
        $entry = new Entry(
            new Feed('https://example.com/feed'),
            'guid',
            'https://example.com/a',
            'Article',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
        $entry->recordText($entry->getText()->withContentHtml('<p>Full body.</p>'));
        $entry->recordText($entry->getText()->withSummary('A short summary.'));

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertArrayNotHasKey('contentHtml', $json);
        self::assertSame('A short summary.', $json['excerpt']);
    }

    public function testListRowCarriesTheEntrysOwnFields(): void
    {
        $entry = new Entry(
            new Feed('https://example.com/feed'),
            'guid',
            'https://example.com/a',
            'Article',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
        $entry->setPublishedAt(new \DateTimeImmutable('2026-09-06T10:00:00Z'));
        $entry->setAuthor(new EntryAuthor('A. Writer'));
        $entry->recordText($entry->getText()->withSummary('A short summary.'));

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame('https://example.com/a', $json['url']);
        self::assertSame('A. Writer', $json['author']);
        self::assertSame('A short summary.', $json['summary']);
        self::assertSame('2026-09-06T10:00:00+00:00', $json['publishedAt']);
        self::assertSame('2026-09-07T00:00:00+00:00', $json['createdAt']);
    }

    public function testPostCarriesItsItemId(): void
    {
        $item = self::withId(CanonicalItems::buildItem(CanonicalItemKind::Lemmy, 'https://lemmy.world/post/7'), 41);
        $item->recordCounts(DiscussionCounts::fromScoreAndComments(12, 5));
        $lemmy = new EntryListRowLemmy(score: 12, community: null, myVote: VoteScore::Up, isOwn: false);
        $copies = [$this->entryTitled('Copy one'), $this->entryTitled('Copy two')];
        foreach ($copies as $copy) {
            $copy->linkTo($item);
        }

        [$first, $second] = array_map(
            fn (Entry $copy): array => JsonMappers::entryJson()->listRow(
                $this->row($copy, new EntryListRowEnrichment(lemmy: $lemmy)),
            ),
            $copies,
        );
        [$firstState, $secondState] = array_map(
            fn (Entry $copy): array => JsonMappers::entryJson()->stateRow(
                $this->row($copy, new EntryListRowEnrichment(lemmy: $lemmy)),
            ),
            $copies,
        );

        self::assertSame(41, $first['canonicalItemId']);
        self::assertSame($first['canonicalItemId'], $second['canonicalItemId']);
        self::assertSame(5, $firstState['commentCount']);
        self::assertSame($firstState['commentCount'], $secondState['commentCount']);
        self::assertSame($firstState['myVote'], $secondState['myVote']);
        self::assertSame($firstState['score'], $secondState['score']);
    }

    public function testAPostsLikeCountIsEmitted(): void
    {
        $item = self::withId(
            CanonicalItems::buildItem(CanonicalItemKind::Bluesky, 'at://did:plc:alice/app.bsky.feed.post/1'),
            42,
        );
        $item->recordCounts(DiscussionCounts::fromCommentsAndLikes(2, 0));
        $copies = [$this->entryTitled('Copy one'), $this->entryTitled('Copy two')];
        foreach ($copies as $copy) {
            $copy->linkTo($item);
        }

        [$first, $second] = array_map(
            fn (Entry $copy): array => JsonMappers::entryJson()->stateRow($this->row($copy)),
            $copies,
        );

        self::assertSame(0, $first['likeCount']);
        self::assertSame(0, $second['likeCount']);
    }

    public function testArticleCarriesNullItemId(): void
    {
        $json = JsonMappers::entryJson()->listRow($this->row($this->entryTitled('Article')));

        self::assertArrayHasKey('canonicalItemId', $json);
        self::assertNull($json['canonicalItemId']);
    }

    public function testListRowCarriesNoStateKey(): void
    {
        $row = $this->row($this->entryTitled('Article'))
            ->withDuplicates([$this->row($this->entryTitled('Copy'))])
            ->withFoldedShares([$this->row($this->entryTitled('Post'))]);

        $json = JsonMappers::entryJson()->listRow($row);

        self::assertSame([], array_intersect_key($json, array_flip(self::STATE_KEYS)));
        self::assertSame([], array_intersect_key($json['duplicates'][0], array_flip(self::STATE_KEYS)));
        self::assertSame([], array_intersect_key($json['foldedShares'][0], array_flip(self::STATE_KEYS)));
        self::assertArrayHasKey('isHidden', $json);
        self::assertArrayHasKey('isViewed', $json);
    }

    public function testDetailStillCarriesTheState(): void
    {
        $json = JsonMappers::entryJson()->detail(
            $this->row($this->entryTitled('Article')),
            new ServedChaptersModel([], null),
            null,
        );

        self::assertSame([], array_diff(self::STATE_KEYS, array_keys($json)));
    }

    public function testStateRowCarriesExactlyTheStateKeys(): void
    {
        $keys = array_keys(JsonMappers::entryJson()->stateRow($this->row($this->entryTitled('Article'))));

        self::assertEqualsCanonicalizing([
            'id', 'isFavorite', 'isKept', 'keptAt', 'isLiked', 'isShared', 'savedSearches', 'labels', 'story',
            'social', 'myVote', 'isOwnLemmyPost', 'score', 'likeCount', 'commentCount',
        ], $keys);
    }

    public function testStateRowNamesTheStory(): void
    {
        $groupings = new EntryListRowGroupings(story: new EntryListRowStory(12, 5));
        $row = $this->row($this->entryTitled('Article'), new EntryListRowEnrichment(groupings: $groupings));

        self::assertSame(['id' => 12, 'entryCount' => 5], JsonMappers::entryJson()->stateRow($row)['story']);
    }

    public function testAnEntryInNoStorySaysSo(): void
    {
        self::assertNull(JsonMappers::entryJson()->stateRow($this->row($this->entryTitled('Article')))['story']);
    }

    public function testAnEntryWithoutASocialStateSaysSo(): void
    {
        self::assertNull(JsonMappers::entryJson()->stateRow($this->row($this->entryTitled('Article')))['social']);
    }

    public function testASocialPostCarriesItsNetworkWhetherTheUserLikedItAndWhetherTheyCan(): void
    {
        $row = $this->row(
            $this->entryTitled('Post'),
            new EntryListRowEnrichment(social: new EntryListRowSocial(SocialNetwork::Bluesky, true, true)),
        );

        self::assertSame(
            ['network' => 'bluesky', 'isLiked' => true, 'canLike' => true, 'isOwn' => false],
            JsonMappers::entryJson()->stateRow($row)['social'],
        );
    }

    public function testTheReadersDownVoteIsSentAsMinusOne(): void
    {
        $lemmy = new EntryListRowLemmy(null, null, VoteScore::Down, isOwn: false);
        $row = $this->row($this->entryTitled('Post'), new EntryListRowEnrichment(lemmy: $lemmy));

        self::assertSame(-1, JsonMappers::entryJson()->stateRow($row)['myVote']);
    }

    public function testMyOwnLemmyPostSaysItIsMine(): void
    {
        $lemmy = new EntryListRowLemmy(null, null, null, isOwn: true);
        $row = $this->row($this->entryTitled('Post'), new EntryListRowEnrichment(lemmy: $lemmy));

        self::assertTrue(JsonMappers::entryJson()->stateRow($row)['isOwnLemmyPost']);
    }

    public function testAnEntryWithoutALemmyRowIsNoOwnLemmyPost(): void
    {
        self::assertFalse(
            JsonMappers::entryJson()->stateRow($this->row($this->entryTitled('Article')))['isOwnLemmyPost'],
        );
    }

    public function testALemmyPostNamesItsCommunity(): void
    {
        $row = $this->lemmyRow();

        $json = JsonMappers::entryJson()->listRow($row);
        $state = JsonMappers::entryJson()->stateRow($row);

        self::assertSame(['name' => 'technology', 'url' => 'https://lemmy.world/c/technology'], $json['community']);
        self::assertSame(5, $state['score']);
    }

    public function testAnArticleHasNoCommunity(): void
    {
        $json = JsonMappers::entryJson()->listRow($this->row($this->entryTitled('Article')));

        self::assertNull($json['community']);
        self::assertNull(JsonMappers::entryJson()->stateRow($this->row($this->entryTitled('Article')))['score']);
    }

    public function testAnEntryTheReaderCannotVoteOnSendsNoVote(): void
    {
        $row = $this->row($this->entryTitled('Article'));

        self::assertNull(JsonMappers::entryJson()->stateRow($row)['myVote']);
    }

    public function testMyOwnPostSaysItIsMine(): void
    {
        $row = $this->row(
            $this->entryTitled('Post'),
            new EntryListRowEnrichment(social: new EntryListRowSocial(SocialNetwork::Bluesky, false, true, true)),
        );

        self::assertSame(
            ['network' => 'bluesky', 'isLiked' => false, 'canLike' => true, 'isOwn' => true],
            JsonMappers::entryJson()->stateRow($row)['social'],
        );
    }

    public function testAPostOnANetworkWithoutAnAccountSaysItCannotBeLiked(): void
    {
        $row = $this->row(
            $this->entryTitled('Post'),
            new EntryListRowEnrichment(social: new EntryListRowSocial(SocialNetwork::Mastodon, false, false)),
        );

        self::assertSame(
            ['network' => 'mastodon', 'isLiked' => false, 'canLike' => false, 'isOwn' => false],
            JsonMappers::entryJson()->stateRow($row)['social'],
        );
    }

    public function testTheEnrichedDiscussionStandsInForTheStoredOne(): void
    {
        $entry = $this->entryTitled('Post');
        $entry->setDiscussion(Discussion::withCommentsFeed(
            'https://example.com/a#comments',
            'https://example.com/a/feed',
            CommentsLoad::Manual,
        ));
        $row = $this->row(
            $entry,
            new EntryListRowEnrichment(
                discussion: new EntryListRowDiscussion('https://example.com/a', CommentsLoad::Auto),
            ),
        );

        $json = JsonMappers::entryJson()->listRow($row);

        self::assertSame('auto', $json['comments']);
        self::assertSame('https://example.com/a', $json['discussionUrl']);
    }

    public function testAnArticleKeepsItsOwnDiscussion(): void
    {
        $entry = $this->entryTitled('Article');
        $entry->setDiscussion(Discussion::withCommentsFeed(
            'https://example.com/a#comments',
            'https://example.com/a/feed',
            CommentsLoad::Manual,
        ));

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame('manual', $json['comments']);
        self::assertSame('https://example.com/a#comments', $json['discussionUrl']);
    }

    public function testDiscussionHomeUrlComesFromTheEntry(): void
    {
        $entry = $this->entryTitled('Post');
        $entry->setDiscussion(Discussion::platformThread(self::LEMMY_POST)->withHomeUrl(self::HOME_POST));

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame(self::HOME_POST, $json['discussionHomeUrl']);
        self::assertSame(self::LEMMY_POST, $json['discussionUrl']);
    }

    public function testDiscussionHomeUrlComesFromADuplicateWhenTheShownCopyHasNone(): void
    {
        $item = self::withId(CanonicalItems::buildItem(CanonicalItemKind::Lemmy, self::LEMMY_POST), 51);
        $shown = $this->entryTitled('Community copy');
        $shown->setDiscussion(Discussion::platformThread(self::LEMMY_POST));
        $shown->linkTo($item);
        $accountCopy = $this->entryTitled('Account copy');
        $accountCopy->setDiscussion(Discussion::platformThread(self::LEMMY_POST)->withHomeUrl(self::HOME_POST));
        $accountCopy->linkTo($item);
        $row = $this->row($shown)->withDuplicates([$this->row($accountCopy)]);

        $json = JsonMappers::entryJson()->listRow($row);

        self::assertSame(self::HOME_POST, $json['discussionHomeUrl']);
    }

    public function testDiscussionHomeUrlNeverComesFromACrossPostOfAnotherItem(): void
    {
        $shown = $this->entryTitled('Post A');
        $shown->setDiscussion(Discussion::platformThread(self::LEMMY_POST));
        $shown->linkTo(self::withId(CanonicalItems::buildItem(CanonicalItemKind::Lemmy, self::LEMMY_POST), 52));
        $crossPost = $this->entryTitled('Post B');
        $crossPost->setDiscussion(
            Discussion::platformThread('https://feddit.org/post/3')->withHomeUrl('https://home.example/post/77'),
        );
        $crossPost->linkTo(
            self::withId(CanonicalItems::buildItem(CanonicalItemKind::Lemmy, 'https://feddit.org/post/3'), 53),
        );
        $row = $this->row($shown)->withDuplicates([$this->row($crossPost)]);

        $json = JsonMappers::entryJson()->listRow($row);

        self::assertNull($json['discussionHomeUrl']);
    }

    public function testDiscussionHomeUrlIsNullWithoutOne(): void
    {
        $json = JsonMappers::entryJson()->listRow($this->row($this->entryTitled('Article')));

        self::assertNull($json['discussionHomeUrl']);
    }

    public function testTheStoredCommentCountIsEmitted(): void
    {
        $entry = $this->entryTitled('Post');
        $entry->selectDiscussionCounts()->recordCounts(DiscussionCounts::fromScoreAndComments(-3, 0));

        $json = JsonMappers::entryJson()->stateRow($this->row($entry));

        self::assertNull($json['score']);
        self::assertSame(0, $json['commentCount']);
    }

    public function testAPlainEntryHasNoDiscussionCounts(): void
    {
        $json = JsonMappers::entryJson()->stateRow($this->row($this->entryTitled('Article')));

        self::assertNull($json['score']);
        self::assertNull($json['commentCount']);
        self::assertNull($json['likeCount']);
    }

    public function testAnArticleWithoutADiscussionHasNone(): void
    {
        $json = JsonMappers::entryJson()->listRow($this->row($this->entryTitled('Article')));

        self::assertNull($json['comments']);
        self::assertNull($json['discussionUrl']);
    }

    public function testStateRowCarriesTheLocalLike(): void
    {
        $liked = new EntryListRow(
            $this->entryTitled('Liked'),
            new EntryListRowSubscription(1, 'Source'),
            new EntryListRowMarks(
                isHidden: false,
                favoritedAt: null,
                keptAt: null,
                isLiked: true,
                viewedAt: null,
                sharedAt: null,
                computedSortInstant: null,
            ),
            null,
        );

        self::assertTrue(JsonMappers::entryJson()->stateRow($liked)['isLiked']);
        self::assertFalse(JsonMappers::entryJson()->stateRow($this->row($this->entryTitled('Plain')))['isLiked']);
    }

    public function testStateRowCarriesWhenTheEntryWasKept(): void
    {
        $kept = new EntryListRow(
            $this->entryTitled('Kept'),
            new EntryListRowSubscription(1, 'Source'),
            new EntryListRowMarks(
                isHidden: false,
                favoritedAt: null,
                keptAt: new \DateTimeImmutable('2026-12-20 09:30:00', new \DateTimeZone('UTC')),
                isLiked: false,
                viewedAt: null,
                sharedAt: null,
                computedSortInstant: null,
            ),
            null,
        );

        self::assertSame('2026-12-20T09:30:00+00:00', JsonMappers::entryJson()->stateRow($kept)['keptAt']);
        self::assertNull(JsonMappers::entryJson()->stateRow($this->row($this->entryTitled('Plain')))['keptAt']);
    }

    public function testListRowKeepsItsShapeAndCarriesTheEnrichment(): void
    {
        $card = new LinkCardContent('https://i.example/chart', 'Chart', null, null, 'i.example');
        $savedSearch = ['id' => 3, 'slug' => '3-climate', 'term' => 'climate'];
        $label = ['id' => 7, 'name' => 'Read later', 'color' => '#ff8800', 'icon' => 'bookmark'];
        $row = new EntryListRow(
            $this->entryTitled('Enriched'),
            new EntryListRowSubscription(1, 'Source'),
            new EntryListRowMarks(
                isHidden: false,
                favoritedAt: null,
                keptAt: null,
                isLiked: false,
                viewedAt: null,
                sharedAt: null,
                computedSortInstant: null,
            ),
            null,
            enrichment: new EntryListRowEnrichment(
                ['Politics'],
                new EntryListRowGroupings([$savedSearch], [$label]),
                [$card],
                true,
            ),
        );

        $json = JsonMappers::entryJson()->listRow($row);

        self::assertSame(
            [
                'id', 'pending', 'summary', 'excerpt', 'imageUrl', 'imageWidth', 'imageHeight',
                'imageRenditions', 'media', 'linkCards', 'thread', 'threadLength', 'share', 'quote',
                'canonicalItemId', 'title', 'url', 'discussionUrl', 'discussionHomeUrl',
                'comments',
                'author', 'authorHandle', 'imageAspectRatio', 'attachments', 'categories', 'publishedAt', 'createdAt',
                'subscriptionId', 'source', 'poster',
                'faviconUrl', 'isHidden', 'isViewed',
                'shortPlayerUrl', 'titleDerived', 'community',
                'duplicates', 'foldedShares',
            ],
            array_keys($json),
        );
        self::assertSame(['Politics'], $json['categories']);
        $state = JsonMappers::entryJson()->stateRow($row);
        self::assertSame([$savedSearch], $state['savedSearches']);
        self::assertSame([$label], $state['labels']);
        self::assertSame(['https://i.example/chart'], array_column($json['linkCards'], 'url'));
        self::assertTrue($json['pending']);
    }

    public function testDetailHasContentHtmlAndListShapedDuplicates(): void
    {
        $sibling = new Entry(
            new Feed('https://example.com/other-feed'),
            'sibling-guid',
            'https://example.com/dup',
            'Sibling',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
        $sibling->recordText($sibling->getText()->withContentHtml('<p>Sibling body.</p>'));
        $entry = new Entry(
            new Feed('https://example.com/feed'),
            'guid',
            'https://example.com/dup',
            'Survivor',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
        $entry->recordText($entry->getText()->withContentHtml('<p>Full body.</p>'));
        $row = $this->row($entry)->withDuplicates([$this->row($sibling)]);

        $served = new ServedChaptersModel([], $row->entry->getText()->getContentHtml());
        $json = JsonMappers::entryJson()->detail($row, $served, null);

        self::assertSame('<p>Full body.</p>', $json['contentHtml'] ?? null);
        self::assertArrayNotHasKey('contentHtml', $json['duplicates'][0]);
    }

    public function testShipsTheNormalisedPlayerOfAYouTubeShort(): void
    {
        $short = $this->entryAt('https://m.youtube.com/shorts/GhUuOxrCato?feature=share');

        self::assertSame(
            'https://www.youtube-nocookie.com/embed/GhUuOxrCato#shorts',
            JsonMappers::entryJson()->listRow($this->row($short))['shortPlayerUrl'],
        );
    }

    public function testShipsNoShortPlayerForAnyOtherEntry(): void
    {
        $watchPage = $this->entryAt('https://www.youtube.com/watch?v=GhUuOxrCato');

        self::assertNull(JsonMappers::entryJson()->listRow($this->row($watchPage))['shortPlayerUrl']);
        self::assertNull(JsonMappers::entryJson()->listRow($this->row($this->entryAt(null)))['shortPlayerUrl']);
    }

    public function testStatesTheCoverAspectOfAShort(): void
    {
        $json = JsonMappers::entryJson()->listRow(
            $this->row($this->entryAt('https://www.youtube.com/shorts/GhUuOxrCato')),
        );

        self::assertSame(9 / 16, $json['imageAspectRatio']);
    }

    public function testStatesNoCoverAspectForAnImageShownAsIs(): void
    {
        $json = JsonMappers::entryJson()->listRow(
            $this->row($this->entryAt('https://www.youtube.com/watch?v=GhUuOxrCato')),
        );

        self::assertNull($json['imageAspectRatio']);
        $article = $this->entryAt('https://example.com/shorts/GhUuOxrCato');
        self::assertNull(JsonMappers::entryJson()->listRow($this->row($article))['imageAspectRatio']);
        self::assertNull(JsonMappers::entryJson()->listRow($this->row($this->entryAt(null)))['imageAspectRatio']);
    }

    public function testMarksAShortAmongTheDuplicates(): void
    {
        $sibling = $this->entryAt('https://www.youtube.com/shorts/GhUuOxrCato');
        $row = $this->row($this->entryAt('https://example.com/a'))->withDuplicates([$this->row($sibling)]);

        $json = JsonMappers::entryJson()->listRow($row);

        self::assertNull($json['shortPlayerUrl']);
        self::assertSame(
            'https://www.youtube-nocookie.com/embed/GhUuOxrCato#shorts',
            $json['duplicates'][0]['shortPlayerUrl'],
        );
    }

    public function testAnUntitledBlueskyPostStoredBeforeItsMediaLeftTheBodyHasMediaAndNoExcerpt(): void
    {
        $entry = $this->entryTitled('');
        $entry->setHeadline(Headline::untitledPost());
        $entry->recordText($entry->getText()->withContentHtml(
            '<figure class="post-images"><img src="https://v.test/p.jpg" alt=""></figure>'
            . '<p><a href="https://bsky.app/profile/a/post/1">View embedded content on Bluesky</a></p>',
        ));
        $entry->setMedia([new EntryMedium('https://v.test/p.m3u8', 'video', 1080, 1920)], []);

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame('', $json['excerpt']);
        self::assertSame('https://v.test/p.m3u8', $json['media'][0]['url']);
    }

    public function testAnUntitledPostKeepsTheTextOfItsSummary(): void
    {
        $entry = $this->entryTitled('');
        $entry->setHeadline(Headline::untitledPost());
        $entry->recordText($entry->getText()->withSummary('Words that live only in the summary.'));
        $entry->recordText($entry->getText()->withContentHtml(
            '<p><a href="https://bsky.app/profile/a/post/1">View embedded content on Bluesky</a></p>',
        ));

        self::assertSame(
            'Words that live only in the summary.',
            JsonMappers::entryJson()->listRow($this->row($entry))['excerpt'],
        );
    }

    public function testAPostSendsItsWholeTextWithItsLineBreaks(): void
    {
        $text = str_repeat('word ', 150) . "end.\nSecond paragraph.";
        $entry = $this->entryTitled('word word');
        $entry->setHeadline(Headline::derived('word word'));
        $entry->recordText($entry->getText()->withSummary($text));

        self::assertSame($text, JsonMappers::entryJson()->listRow($this->row($entry))['excerpt']);
    }

    public function testAnArticleExcerptStaysOneShortParagraph(): void
    {
        $entry = $this->entryTitled('Article');
        $entry->recordText($entry->getText()->withSummary(str_repeat('word ', 150) . "end.\nSecond paragraph."));

        self::assertSame(
            trim(str_repeat('word ', 100)),
            JsonMappers::entryJson()->listRow($this->row($entry))['excerpt'],
        );
    }

    public function testAnUntitledArticleKeepsItsExcerpt(): void
    {
        $entry = $this->entryTitled('');
        $entry->recordText($entry->getText()->withContentHtml('<p>Some body text.</p>'));

        self::assertSame('Some body text.', JsonMappers::entryJson()->listRow($this->row($entry))['excerpt']);
    }

    private function entryAt(?string $url): Entry
    {
        return new Entry(
            new Feed('https://example.com/feed'),
            'guid',
            $url,
            'Video',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
    }

    private function entryTitled(string $title): Entry
    {
        return new Entry(
            new Feed('https://example.com/feed'),
            'guid',
            'https://example.com/a',
            $title,
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
    }

    public function testAPrivateFeedEntryNamesItsAuthorAsThePosterAndKeepsTheFeedAsTheSource(): void
    {
        $entry = $this->entryOfFeedWithFormat(
            SourceFormat::BLUESKY_API,
            new EntryAuthor('POLITICO Europe', 'https://bsky.app/profile/politico.eu', 'https://cdn.example/p.png'),
        );

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame('Source', $json['source']);
        self::assertSame([
            'name' => 'POLITICO Europe',
            'url' => 'https://bsky.app/profile/politico.eu',
            'imageUrl' => 'https://cdn.example/p.png',
        ], $json['poster']);
    }

    public function testAPrivateFeedEntryWithoutAnAuthorHasNoPoster(): void
    {
        $entry = $this->entryOfFeedWithFormat(
            SourceFormat::MASTODON_API,
            new EntryAuthor(profileUrl: 'https://bsky.app/profile/politico.eu'),
        );

        self::assertNull(JsonMappers::entryJson()->listRow($this->row($entry))['poster']);
    }

    public function testAPrivateFeedEntryWithAnEmptyAuthorHasNoPoster(): void
    {
        $entry = $this->entryOfFeedWithFormat(SourceFormat::MASTODON_API, new EntryAuthor(''));

        self::assertNull(JsonMappers::entryJson()->listRow($this->row($entry))['poster']);
    }

    public function testAnOrdinaryFeedEntryHasNoPosterEvenWithAnAuthorProfile(): void
    {
        $entry = $this->entryOfFeedWithFormat(
            SourceFormat::XML,
            new EntryAuthor('A. Writer', 'https://example.com/writer', 'https://cdn.example/writer.png'),
        );

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame('Source', $json['source']);
        self::assertNull($json['poster']);
    }

    public function testAProfileFeedEntryShowsThePersonsPictureAndLinksTheirProfile(): void
    {
        $entry = $this->profileFeedEntry('https://cdn.example/politico.jpg');

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame('Source', $json['source']);
        self::assertSame([
            'name' => 'Source',
            'url' => 'https://bsky.app/profile/politico.eu',
            'imageUrl' => 'https://cdn.example/politico.jpg',
        ], $json['poster']);
    }

    public function testAProfileFeedEntryNeverLinksASiteThatIsNoWebPage(): void
    {
        $entry = $this->profileFeedEntry(null);
        $entry->getFeed()->setSiteUrl('javascript://evil.example/%0Aalert(1)');

        self::assertNull(JsonMappers::entryJson()->listRow($this->row($entry))['poster']['url'] ?? null);
        self::assertNotNull(JsonMappers::entryJson()->listRow($this->row($entry))['poster']);
    }

    public function testAProfileFeedEntryWithAnAvatarOfItsOwnShowsThatOne(): void
    {
        $entry = $this->profileFeedEntry('https://cdn.example/politico.jpg');
        $entry->setAuthor(new EntryAuthor(avatarUrl: 'https://cdn.example/reposted.jpg'));

        self::assertSame(
            'https://cdn.example/reposted.jpg',
            JsonMappers::entryJson()->listRow($this->row($entry))['poster']['imageUrl'] ?? null,
        );
    }

    public function testAProfileFeedEntryWithoutAPictureHasAPosterWithoutAnImage(): void
    {
        $poster = JsonMappers::entryJson()->listRow($this->row($this->profileFeedEntry(null)))['poster'];

        self::assertNotNull($poster);
        self::assertNull($poster['imageUrl']);
    }

    public function testAProfileFeedStoredWithoutANetworkHasNoPoster(): void
    {
        $entry = $this->profileFeedEntry('https://cdn.example/politico.jpg');
        $entry->getFeed()->classifyAs(null);

        self::assertNull(JsonMappers::entryJson()->listRow($this->row($entry))['poster']);
    }

    public function testACommunityFeedShowsThePostsOwnAuthor(): void
    {
        $entry = $this->communityFeedEntry(SocialNetwork::Lemmy);
        $entry->setAuthor(new EntryAuthor('ada', 'https://feddit.example/u/ada'));

        self::assertSame(
            ['name' => 'ada', 'url' => 'https://feddit.example/u/ada', 'imageUrl' => null],
            JsonMappers::entryJson()->listRow($this->row($entry))['poster'],
        );
    }

    public function testARowCarriesTheHandleAnAccountMuteMatches(): void
    {
        $entry = $this->communityFeedEntry(SocialNetwork::Lemmy);
        $entry->setAuthor(new EntryAuthor('Ada Lovelace', 'https://feddit.example/u/Ada'));

        self::assertSame('ada@feddit.example', JsonMappers::entryJson()->listRow($this->row($entry))['authorHandle']);
    }

    public function testAnEntryOutsideASocialNetworkHasNoHandle(): void
    {
        $entry = $this->entryTitled('Article');
        $entry->setAuthor(new EntryAuthor('A. Writer', 'https://feddit.example/u/ada'));

        self::assertNull(JsonMappers::entryJson()->listRow($this->row($entry))['authorHandle']);
    }

    public function testAMastodonProfileFeedStillShowsTheSubscriptionTitle(): void
    {
        $entry = $this->communityFeedEntry(SocialNetwork::Mastodon);
        $entry->setAuthor(new EntryAuthor('ada', 'https://feddit.example/u/ada'));

        self::assertSame('Source', JsonMappers::entryJson()->listRow($this->row($entry))['poster']['name'] ?? null);
    }

    private function communityFeedEntry(SocialNetwork $network): Entry
    {
        $feed = new Feed('https://feddit.example/feeds/c/rss.xml');
        $feed->classifyAs($network);

        return new Entry(
            $feed,
            'guid',
            'https://feddit.example/post/1',
            'Post',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
    }

    private function profileFeedEntry(?string $feedImageUrl): Entry
    {
        $feed = new Feed('https://bsky.app/profile/politico.eu/rss');
        $feed->setSiteUrl('https://bsky.app/profile/politico.eu');
        $feed->setImageUrl($feedImageUrl);
        $feed->classifyAs(SocialNetwork::Bluesky);

        return new Entry(
            $feed,
            'guid',
            'https://bsky.app/profile/politico.eu/post/1',
            'Post',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
    }

    public function testASavedSocialPostNamesItsPosterAndTheSavedFeedStaysTheSource(): void
    {
        $entry = $this->entryOfFeedWithFormat(
            SourceFormat::SAVED,
            new EntryAuthor('Bob', 'https://bsky.app/profile/did:plc:bob', 'https://cdn.example/bob.jpg'),
        );
        $entry->getFeed()->classifyAs(SocialNetwork::Bluesky);

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertSame('Source', $json['source']);
        self::assertSame([
            'name' => 'Bob',
            'url' => 'https://bsky.app/profile/did:plc:bob',
            'imageUrl' => 'https://cdn.example/bob.jpg',
        ], $json['poster']);
    }

    public function testASavedArticleNamesItsOriginFeedAndShowsItsIconNotItsAuthor(): void
    {
        $entry = $this->entryOfFeedWithFormat(SourceFormat::SAVED, new EntryAuthor('A. Writer'));
        $entry->getFeed()->setFaviconUrl('https://saved.example/none.ico');

        $json = JsonMappers::entryJson()->listRow($this->row(
            $entry,
            new EntryListRowEnrichment(origin: new EntryOrigin('Heise', 'https://heise.example/favicon.ico')),
        ));

        self::assertSame(['name' => 'Heise', 'url' => null, 'imageUrl' => null], $json['poster']);
        self::assertSame('https://heise.example/favicon.ico', $json['faviconUrl']);
    }

    public function testASavedArticleWithoutAnOriginHasNoPosterAndTheFeedsIcon(): void
    {
        $entry = $this->entryOfFeedWithFormat(SourceFormat::SAVED, new EntryAuthor('A. Writer'));
        $entry->getFeed()->setFaviconUrl('https://saved.example/feed.ico');

        $json = JsonMappers::entryJson()->listRow($this->row($entry));

        self::assertNull($json['poster']);
        self::assertSame('https://saved.example/feed.ico', $json['faviconUrl']);
    }

    private function entryOfFeedWithFormat(string $sourceFormat, EntryAuthor $author): Entry
    {
        $feed = new Feed('https://example.com/feed');
        $feed->setSourceFormat($sourceFormat);
        $entry = new Entry(
            $feed,
            'guid',
            'https://example.com/a',
            'Post',
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
            new \DateTimeImmutable('2026-09-07T00:00:00Z'),
        );
        $entry->setAuthor($author);

        return $entry;
    }

    private function lemmyRow(): EntryListRow
    {
        $entry = $this->entryTitled('Post');
        $community = PostCommunity::fromIdentityAndUrl('Technology@lemmy.world', 'https://lemmy.world/c/technology');

        $lemmy = new EntryListRowLemmy(5, $community, null, isOwn: false);

        return $this->row($entry, new EntryListRowEnrichment(lemmy: $lemmy));
    }

    private function row(Entry $entry, EntryListRowEnrichment $enrichment = new EntryListRowEnrichment()): EntryListRow
    {
        return new EntryListRow(
            $entry,
            new EntryListRowSubscription(1, 'Source'),
            new EntryListRowMarks(
                isHidden: false,
                favoritedAt: null,
                keptAt: null,
                isLiked: false,
                viewedAt: null,
                sharedAt: null,
                computedSortInstant: null,
            ),
            null,
            enrichment: $enrichment,
        );
    }
}
