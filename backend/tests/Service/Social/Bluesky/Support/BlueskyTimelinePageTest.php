<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky\Support;

use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Ingestion\Parser\Support\EntryTitle;
use App\Service\Social\Bluesky\Support\BlueskyTimelinePage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BlueskyTimelinePageTest extends TestCase
{
    private const string ALICE = 'did:plc:alice';
    private const string BOB = 'did:plc:bob';
    private const string POST_URI = 'at://did:plc:bob/app.bsky.feed.post/3abc';
    private const string ROOT_URI = 'at://did:plc:bob/app.bsky.feed.post/3root';
    private const string PARENT_URI = 'at://did:plc:bob/app.bsky.feed.post/3parent';

    public function testAPostBecomesAnEntryWithItsWebUrlAuthorAndUtcDate(): void
    {
        $entry = BlueskyTimelinePage::fromItems([self::item()], self::ALICE)->parsed->entries[0];

        self::assertSame(self::POST_URI, $entry->guid);
        self::assertSame('https://bsky.app/profile/did:plc:bob/post/3abc', $entry->url);
        self::assertSame('Bob', $entry->author);
        self::assertSame('https://bsky.app/profile/bob.bsky.social', $entry->authorUrl);
        self::assertSame('https://cdn.bsky.app/img/avatar/plain/did:plc:bob/abc@jpeg', $entry->authorAvatarUrl);
        self::assertSame('<p>Hello world. More text</p>', $entry->contentHtml);
        self::assertEquals(EntryTitle::buildHeadline(null, '<p>Hello world. More text</p>'), $entry->headline);
        self::assertTrue($entry->headline->derived);
        self::assertSame('2026-10-12 08:00:00', $entry->publishedAt?->format('Y-m-d H:i:s'));
        self::assertSame('UTC', $entry->publishedAt->getTimezone()->getName());
    }

    public function testAPostStatesTheFirstOfItsLanguages(): void
    {
        $item = self::item([], ['record' => [
            'text' => 'Hallo Welt',
            'createdAt' => '2026-10-12T10:00:00+02:00',
            'langs' => ['de-AT', 'en'],
        ]]);

        $entry = BlueskyTimelinePage::fromItems([$item], self::ALICE)->parsed->entries[0];

        self::assertSame('de-AT', $entry->statedLanguage);
    }

    public function testAPostWithoutLanguagesStatesNone(): void
    {
        $entry = BlueskyTimelinePage::fromItems([self::item()], self::ALICE)->parsed->entries[0];

        self::assertNull($entry->statedLanguage);
    }

    public function testAPostWithEmptyLanguagesStatesNone(): void
    {
        $item = self::item([], ['record' => [
            'text' => 'Hallo Welt',
            'createdAt' => '2026-10-12T10:00:00+02:00',
            'langs' => [],
        ]]);

        $entry = BlueskyTimelinePage::fromItems([$item], self::ALICE)->parsed->entries[0];

        self::assertNull($entry->statedLanguage);
    }

    public function testThePostViewIsKeptForItsEmbedAndThePageNamesNoTitle(): void
    {
        $page = BlueskyTimelinePage::fromItems([self::item()], self::ALICE);

        self::assertSame(self::POST_URI, $page->knownShares->findBlueskyPost(self::POST_URI)?->string('uri'));
        self::assertNull($page->parsed->title);
        self::assertNull($page->newestId);
    }

    public function testAPostTheNetworkCountsRepliesForIsKnownAsReplied(): void
    {
        $page = BlueskyTimelinePage::fromItems([self::item(post: ['replyCount' => 1])], self::ALICE);

        self::assertTrue($page->knownShares->hasRepliesFor(self::POST_URI));
    }

    public function testAPostWithoutRepliesIsNotKnownAsReplied(): void
    {
        $unreplied = BlueskyTimelinePage::fromItems([self::item(post: ['replyCount' => 0])], self::ALICE);
        $uncounted = BlueskyTimelinePage::fromItems([self::item()], self::ALICE);

        self::assertFalse($unreplied->knownShares->hasRepliesFor(self::POST_URI));
        self::assertFalse($uncounted->knownShares->hasRepliesFor(self::POST_URI));
    }

    public function testAPostCarriesItsReplyCountAsItsCommentCountAndNoScore(): void
    {
        $counts = BlueskyTimelinePage::fromItems([self::item(post: ['replyCount' => 4])], self::ALICE)
            ->parsed->entries[0]->discussionCounts;

        self::assertSame(4, $counts->commentCount);
        self::assertNull($counts->score);
    }

    public function testAPostWithoutAReplyCountHasNoCommentCount(): void
    {
        $entry = BlueskyTimelinePage::fromItems([self::item()], self::ALICE)->parsed->entries[0];

        self::assertNull($entry->discussionCounts->commentCount);
    }

    public function testAPostCarriesItsLikeCount(): void
    {
        $post = self::item(post: ['replyCount' => 4, 'likeCount' => 11]);

        $counts = BlueskyTimelinePage::fromItems([$post], self::ALICE)->parsed->entries[0]->discussionCounts;

        self::assertSame(11, $counts->likeCount);
        self::assertSame(4, $counts->commentCount);
        self::assertNull($counts->score);
    }

    public function testARepostCarriesTheOriginalPostsLikeCount(): void
    {
        $repost = self::item(
            ['reason' => ['$type' => 'app.bsky.feed.defs#reasonRepost', 'by' => ['did' => 'did:plc:carol']]],
            ['likeCount' => 5],
        );

        $entry = BlueskyTimelinePage::fromItems([$repost], self::ALICE)->parsed->entries[0];

        self::assertSame(5, $entry->discussionCounts->likeCount);
    }

    public function testAPostWithoutALikeCountHasNone(): void
    {
        $entry = BlueskyTimelinePage::fromItems([self::item()], self::ALICE)->parsed->entries[0];

        self::assertNull($entry->discussionCounts->likeCount);
    }

    public function testARepostShowsTheOriginalWithATrailingAttributionAtTheRepostTime(): void
    {
        $item = self::item(['reason' => [
            '$type' => 'app.bsky.feed.defs#reasonRepost',
            'by' => ['did' => 'did:plc:carol', 'handle' => 'carol.bsky.social', 'displayName' => 'Carol <3'],
            'indexedAt' => '2026-10-12T09:30:00Z',
        ]]);

        $entry = BlueskyTimelinePage::fromItems([$item], self::ALICE)->parsed->entries[0];

        self::assertSame(
            '<p>Hello world. More text</p>'
            . '<p>Reposted by <a href="https://bsky.app/profile/carol.bsky.social">Carol &lt;3</a></p>',
            $entry->contentHtml,
        );
        self::assertEquals(EntryTitle::buildHeadline(null, '<p>Hello world. More text</p>'), $entry->headline);
        self::assertSame('2026-10-12 09:30:00', $entry->publishedAt?->format('Y-m-d H:i:s'));
    }

    /** @param array<string, string> $reposter */
    #[DataProvider('malformedReposters')]
    public function testAReposterWithoutANameOrAProfileIsAttributedAsFarAsItCanBe(
        array $reposter,
        string $expected,
    ): void {
        $item = self::item(['reason' => ['$type' => 'app.bsky.feed.defs#reasonRepost', 'by' => $reposter]]);

        self::assertSame(
            $expected,
            BlueskyTimelinePage::fromItems([$item], self::ALICE)->parsed->entries[0]->contentHtml,
        );
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function malformedReposters(): iterable
    {
        yield 'no name' => [['did' => 'did:plc:carol'], '<p>Hello world. More text</p>'];
        yield 'a name but no profile' => [
            ['displayName' => 'Carol <3'],
            '<p>Hello world. More text</p><p>Reposted by Carol &lt;3</p>',
        ];
    }

    /** @param array<string, mixed> $reply */
    #[DataProvider('replies')]
    public function testAReplyIsListedOnlyWhenItAnswersTheAccount(array $reply, int $listed): void
    {
        $page = BlueskyTimelinePage::fromItems([self::item(['reply' => $reply])], self::ALICE);

        self::assertCount($listed, $page->parsed->entries);
        self::assertSame([], $page->selfReplies);
    }

    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function replies(): iterable
    {
        $account = ['did' => self::ALICE, 'viewer' => []];
        $followed = ['did' => 'did:plc:dan', 'viewer' => ['following' => 'at://did:plc:alice/app.bsky.graph.follow/1']];
        $stranger = ['did' => 'did:plc:eve', 'viewer' => []];
        $deleted = ['$type' => 'app.bsky.feed.defs#notFoundPost', 'notFound' => true];

        yield 'to the account' => [self::replyBetween($account, $account), 1];
        yield 'to the account under a followed root' => [self::replyBetween($followed, $account), 1];
        yield 'to a followed account' => [self::replyBetween($followed, $followed), 0];
        yield 'to a stranger' => [self::replyBetween($stranger, $stranger), 0];
        yield 'to a deleted post' => [['root' => $deleted, 'parent' => $deleted], 0];
        yield 'to its author under a followed root' => [
            self::replyBetween($followed, ['did' => self::BOB, 'viewer' => $followed['viewer']]),
            0,
        ];
    }

    public function testARepostOfAReplyIsListed(): void
    {
        $followed = ['did' => 'did:plc:dan', 'viewer' => ['following' => 'at://did:plc:alice/app.bsky.graph.follow/1']];
        $item = self::item([
            'reply' => self::replyBetween($followed, $followed),
            'reason' => ['$type' => 'app.bsky.feed.defs#reasonRepost', 'by' => ['did' => 'did:plc:dan']],
        ]);

        self::assertCount(1, BlueskyTimelinePage::fromItems([$item], self::ALICE)->parsed->entries);
    }

    public function testAReplyNamesItsParentsWebAddress(): void
    {
        $account = ['did' => self::ALICE, 'viewer' => []];
        $item = self::item(['reply' => self::replyBetween($account, $account)], ['record' => [
            'text' => 'Agreed',
            'createdAt' => '2026-10-12T10:00:00+02:00',
            'reply' => ['root' => ['uri' => self::ROOT_URI], 'parent' => ['uri' => self::PARENT_URI]],
        ]]);

        self::assertSame(
            'https://bsky.app/profile/did:plc:bob/post/3parent',
            BlueskyTimelinePage::fromItems([$item], self::ALICE)->parsed->entries[0]->discussion->replyParent,
        );
    }

    public function testAPostThatAnswersNoneNamesNoParent(): void
    {
        $entry = BlueskyTimelinePage::fromItems([self::item()], self::ALICE)->parsed->entries[0];

        self::assertNull($entry->discussion->replyParent);
    }

    public function testAnItemWithoutAPostUriIsSkipped(): void
    {
        $item = JsonNodeModel::fromValue(['post' => ['record' => ['text' => 'orphan']]]);

        self::assertSame([], BlueskyTimelinePage::fromItems([$item], self::ALICE)->parsed->entries);
    }

    public function testAnItemWhoseUriIsNoPostIsSkipped(): void
    {
        $item = JsonNodeModel::fromValue(['post' => ['uri' => 'at://did:plc:bob/app.bsky.feed.like/1']]);

        self::assertSame([], BlueskyTimelinePage::fromItems([$item], self::ALICE)->parsed->entries);
    }

    public function testAHiddenReplyDoesNotEndThePage(): void
    {
        $hidden = self::item(['reply' => ['parent' => ['author' => ['did' => 'did:plc:eve', 'viewer' => []]]]]);

        self::assertCount(1, BlueskyTimelinePage::fromItems([$hidden, self::item()], self::ALICE)->parsed->entries);
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('authorFeedItems')]
    public function testAnAuthorFeedListsOnlyTheProfilesOwnPostsAndSelfThreads(array $overrides, int $shown): void
    {
        self::assertCount(
            $shown,
            BlueskyTimelinePage::fromAuthorItems([self::item($overrides)], self::BOB)->parsed->entries,
        );
    }

    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function authorFeedItems(): iterable
    {
        yield 'an own post' => [[], 1];
        yield 'a repost' => [
            ['reason' => ['$type' => 'app.bsky.feed.defs#reasonRepost', 'by' => ['did' => self::BOB]]],
            0,
        ];
        yield 'a self-thread reply' => [
            ['reply' => ['parent' => ['author' => ['did' => self::BOB, 'viewer' => []]]]],
            1,
        ];
        yield 'a reply to someone else' => [
            ['reply' => ['parent' => ['author' => [
                'did' => 'did:plc:eve',
                'viewer' => ['following' => 'at://x/y/1'],
            ]]]],
            0,
        ];
        yield 'a reply to a deleted post' => [['reply' => ['parent' => ['notFound' => true]]], 0];
    }

    public function testAnAuthorsReplyToTheirOwnThreadIsHandedOnNotListed(): void
    {
        $item = self::item(['reply' => self::reply(self::BOB, self::BOB, self::PARENT_URI)]);

        $page = BlueskyTimelinePage::fromItems([$item], self::ALICE);

        self::assertSame([], $page->parsed->entries);
        $selfReply = $page->selfReplies[0];
        self::assertSame(self::ROOT_URI, $selfReply->rootGuid);
        self::assertSame('https://bsky.app/profile/did:plc:bob/post/3parent', $selfReply->parentUrl);
        self::assertSame(self::POST_URI, $selfReply->entry->guid);
        self::assertSame(self::POST_URI, $selfReply->post->string('uri'));
        self::assertSame(self::POST_URI, $page->knownShares->findBlueskyPost(self::POST_URI)?->string('uri'));
    }

    public function testTheAuthorsOwnFeedHandsItsSelfRepliesOnToo(): void
    {
        $item = self::item(['reply' => self::reply(self::BOB, self::BOB, self::ROOT_URI)]);

        $page = BlueskyTimelinePage::fromAuthorItems([$item], self::BOB);

        self::assertSame([], $page->parsed->entries);
        self::assertSame('https://bsky.app/profile/did:plc:bob/post/3root', $page->selfReplies[0]->parentUrl);
    }

    /** @param array<string, mixed> $item */
    #[DataProvider('notSelfReplies')]
    public function testAnythingButASelfReplyStaysAnEntry(array $item): void
    {
        $page = BlueskyTimelinePage::fromItems([self::item($item)], self::ALICE);

        self::assertCount(1, $page->parsed->entries);
        self::assertSame([], $page->selfReplies);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function notSelfReplies(): iterable
    {
        yield 'a reply to the account' => [['reply' => self::reply(self::ALICE, self::ALICE, self::PARENT_URI)]];
        yield 'a repost of a self-reply' => [[
            'reply' => self::reply(self::BOB, self::BOB, self::PARENT_URI),
            'reason' => [
                '$type' => 'app.bsky.feed.defs#reasonRepost',
                'by' => ['did' => self::ALICE],
                'indexedAt' => '2026-10-12T09:30:00Z',
            ],
        ]];
        yield 'a reply to the account without its root' => [[
            'reply' => ['parent' => ['uri' => self::PARENT_URI, 'author' => ['did' => self::ALICE]]],
        ]];
    }

    /**
     * @param array<string, mixed> $rootAuthor
     * @param array<string, mixed> $parentAuthor
     *
     * @return array<string, mixed>
     */
    private static function replyBetween(array $rootAuthor, array $parentAuthor): array
    {
        return [
            'root' => ['uri' => self::ROOT_URI, 'author' => $rootAuthor],
            'parent' => ['uri' => self::PARENT_URI, 'author' => $parentAuthor],
        ];
    }

    /** @return array<string, mixed> */
    private static function reply(string $rootAuthor, string $parentAuthor, string $parentUri): array
    {
        $followed = ['following' => 'at://did:plc:bob/app.bsky.graph.follow/1'];

        return [
            'root' => ['uri' => self::ROOT_URI, 'author' => ['did' => $rootAuthor, 'viewer' => $followed]],
            'parent' => ['uri' => $parentUri, 'author' => ['did' => $parentAuthor, 'viewer' => $followed]],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @param array<string, mixed> $post
     */
    private static function item(array $overrides = [], array $post = []): JsonNodeModel
    {
        return JsonNodeModel::fromValue($overrides + [
            'post' => $post + [
                'uri' => self::POST_URI,
                'author' => ['did' => 'did:plc:bob', 'handle' => 'bob.bsky.social', 'displayName' => 'Bob',
                    'avatar' => 'https://cdn.bsky.app/img/avatar/plain/did:plc:bob/abc@jpeg',
                ],
                'record' => [
                    '$type' => 'app.bsky.feed.post',
                    'text' => 'Hello world. More text',
                    'createdAt' => '2026-10-12T10:00:00+02:00',
                ],
                'indexedAt' => '2026-10-12T08:00:05Z',
            ],
        ]);
    }
}
