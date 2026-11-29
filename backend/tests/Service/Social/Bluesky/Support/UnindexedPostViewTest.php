<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky\Support;

use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Social\Bluesky\BlueskyThreadReplies;
use App\Service\Social\Bluesky\Support\UnindexedPostView;
use App\Service\Social\BlueskyPost\PostEmbedRenderer;
use App\Tests\Support\SocialApiWiring;
use PHPUnit\Framework\TestCase;

final class UnindexedPostViewTest extends TestCase
{
    private const string REPLY_URI = 'at://did:plc:alice/app.bsky.feed.post/3rep';
    private const string ENTRY_POST = 'at://did:plc:alice/app.bsky.feed.post/3own';
    private const string CREATED_AT = '2026-11-30T10:00:00.000Z';

    public function testTheAssembledViewRendersLikeTheAppViewsViewOfTheSamePost(): void
    {
        $appViewView = JsonNodeModel::fromValue([
            'uri' => self::REPLY_URI,
            'cid' => 'bafy-rep',
            'author' => self::profile(),
            'record' => ['$type' => 'app.bsky.feed.post', ...self::record()],
            'likeCount' => 0,
            'repostCount' => 0,
            'replyCount' => 0,
            'quoteCount' => 0,
            'viewer' => [],
            'indexedAt' => self::CREATED_AT,
        ]);
        $replies = self::replies();

        self::assertEquals(
            $replies->buildPublishedReply($appViewView, self::ENTRY_POST),
            $replies->buildPublishedReply(self::assembled(), self::ENTRY_POST),
        );
    }

    public function testTheAssembledViewCountsZeroSoTheCommentIsAPost(): void
    {
        $comment = self::replies()->buildPublishedReply(self::assembled(), null);

        $post = $comment->post;
        self::assertNotNull($post);
        self::assertSame(self::REPLY_URI, $post->address);
        self::assertSame('did:plc:alice', $post->authorIdentity);
        self::assertFalse($post->viewer->isLiked);
        $counts = $post->counts;
        self::assertSame([0, 0, 0, 0], [$counts->likes, $counts->reposts, $counts->replies, $counts->quotes]);
    }

    public function testTheAssembledViewIsThePostAsSentByItsAuthor(): void
    {
        $view = self::assembled();

        self::assertSame(self::REPLY_URI, $view->string('uri'));
        self::assertSame('Alice', $view->node('author')->string('displayName'));
        self::assertSame('alice.test', $view->node('author')->string('handle'));
        self::assertSame('https://cdn.example/a.jpg', $view->node('author')->string('avatar'));
        self::assertSame('app.bsky.feed.post', $view->node('record')->type());
        self::assertSame('Hi https://x.test', $view->node('record')->string('text'));
        self::assertSame(self::CREATED_AT, $view->string('indexedAt'));
    }

    private static function assembled(): JsonNodeModel
    {
        return UnindexedPostView::build(self::REPLY_URI, self::record(), JsonNodeModel::fromValue([
            ...self::profile(),
            'description' => 'Not part of a post view',
        ]));
    }

    private static function replies(): BlueskyThreadReplies
    {
        return new BlueskyThreadReplies(new PostEmbedRenderer(), SocialApiWiring::commentBodyRenderer());
    }

    /** @return array<string, string> */
    private static function profile(): array
    {
        return [
            'did' => 'did:plc:alice',
            'handle' => 'alice.test',
            'displayName' => 'Alice',
            'avatar' => 'https://cdn.example/a.jpg',
        ];
    }

    /** @return array<string, mixed> */
    private static function record(): array
    {
        return [
            'text' => 'Hi https://x.test',
            'reply' => [
                'root' => ['uri' => 'at://did:plc:bob/app.bsky.feed.post/3abc', 'cid' => 'bafy-post'],
                'parent' => ['uri' => 'at://did:plc:bob/app.bsky.feed.post/3abc', 'cid' => 'bafy-post'],
            ],
            'facets' => [[
                'index' => ['byteStart' => 3, 'byteEnd' => 17],
                'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://x.test']],
            ]],
            'createdAt' => self::CREATED_AT,
        ];
    }
}
