<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky\Support;

use App\Entity\DiscussionCounts;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Parser\Support\DateParser;
use App\Service\Ingestion\Parser\Support\EntryTitle;
use App\Service\Social\BlueskyPost\Support\AtPostUri;
use App\Service\Social\BlueskyPost\Support\BlueskyRichText;
use App\Service\Social\Completion\Model\KnownSharesModel;
use App\Service\Social\Social\Model\TimelinePageModel;
use App\Service\Social\Social\Model\TimelineSelfReplyModel;
use App\Service\Social\Social\Support\ShareAttribution;

/** A timeline, list, feed or author-feed answer as entries and self-replies, post views kept for embeds. */
final class BlueskyTimelinePage
{
    private const string REPOST = 'app.bsky.feed.defs#reasonRepost';

    /** @param list<JsonNodeModel> $items the answer's `feed` */
    public static function fromItems(array $items, string $accountDid): TimelinePageModel
    {
        return self::buildPage($items, static fn (JsonNodeModel $item): bool => self::isShown($item, $accountDid));
    }

    /**
     * What the profile's public RSS lists: its own posts and its replies to itself, never a repost.
     *
     * @param list<JsonNodeModel> $items the answer's `feed`
     */
    public static function fromAuthorItems(array $items, string $authorDid): TimelinePageModel
    {
        return self::buildPage($items, static fn (JsonNodeModel $item): bool => self::isAuthorsOwn($item, $authorDid));
    }

    /**
     * @param list<JsonNodeModel>          $items
     * @param \Closure(JsonNodeModel): bool $isShown
     */
    private static function buildPage(array $items, \Closure $isShown): TimelinePageModel
    {
        $entries = [];
        $selfReplies = [];
        $posts = [];
        foreach ($items as $item) {
            $entry = $isShown($item) ? self::parseEntry($item) : null;
            if (null === $entry) {
                continue;
            }
            $posts[$entry->guid] = $item->node('post');
            $selfReply = self::detectSelfReply($item, $entry);
            if (null === $selfReply) {
                $entries[] = $entry;
                continue;
            }
            $selfReplies[] = $selfReply;
        }

        return TimelinePageModel::fromEntries($entries, KnownSharesModel::fromBlueskyPosts($posts), null)
            ->withSelfReplies($selfReplies);
    }

    private static function detectSelfReply(JsonNodeModel $item, ParsedEntryModel $entry): ?TimelineSelfReplyModel
    {
        $reply = $item->node('reply');
        $rootUri = $reply->node('root')->string('uri');
        $parentUrl = AtPostUri::webUrl($reply->node('parent')->string('uri') ?? '');
        if (null === $rootUri || null === $parentUrl || !self::continuesOwnThread($item)) {
            return null;
        }

        return new TimelineSelfReplyModel($rootUri, $parentUrl, $entry, $item->node('post'));
    }

    /** A reply to its author's own post, under a root they wrote, and not a repost of one. */
    private static function continuesOwnThread(JsonNodeModel $item): bool
    {
        $author = $item->node('post')->node('author')->string('did');
        $reply = $item->node('reply');

        return null !== $author
            && self::REPOST !== $item->node('reason')->type()
            && $author === $reply->node('parent')->node('author')->string('did')
            && $author === $reply->node('root')->node('author')->string('did');
    }

    private static function isAuthorsOwn(JsonNodeModel $item, string $authorDid): bool
    {
        if (self::REPOST === $item->node('reason')->type()) {
            return false;
        }

        return !$item->has('reply')
            || $authorDid === $item->node('reply')->node('parent')->node('author')->string('did');
    }

    /** A reply is listed alone, so it is kept only when it answers the account; a self-thread is folded. */
    private static function isShown(JsonNodeModel $item, string $accountDid): bool
    {
        if (!$item->has('reply') || self::REPOST === $item->node('reason')->type()) {
            return true;
        }

        return $accountDid === $item->node('reply')->node('parent')->node('author')->string('did')
            || self::continuesOwnThread($item);
    }

    private static function parseEntry(JsonNodeModel $item): ?ParsedEntryModel
    {
        $post = $item->node('post');
        $uri = $post->string('uri');
        $url = AtPostUri::webUrl($uri ?? '');
        if (null === $uri || null === $url) {
            return null;
        }
        $record = $post->node('record');
        $author = $post->node('author');
        $text = BlueskyRichText::asHtml($record->text('text') ?? '', $record->nodes('facets'));

        $entry = (new ParsedEntryModel(
            guid: $uri,
            url: $url,
            headline: EntryTitle::buildHeadline(null, $text),
            author: BlueskyAuthor::name($author),
            summary: null,
            contentHtml: self::withRepostAttribution($text, $item->node('reason')),
            publishedAt: DateParser::parse(self::resolvePostedAt($item)),
            authorUrl: BlueskyAuthor::profile($author),
            authorAvatarUrl: BlueskyAuthor::avatar($author),
            statedLanguage: $record->node('langs')->string('0'),
        ))->withDiscussionCounts(
            DiscussionCounts::fromCommentsAndLikes($post->int('replyCount'), $post->int('likeCount')),
        );

        $parentUri = $record->node('reply')->node('parent')->string('uri');

        return $entry->withReplyParent(null === $parentUri ? null : AtPostUri::webUrl($parentUri) ?? $parentUri);
    }

    /** A repost lands in the timeline when it was reposted, not when the original was written. */
    private static function resolvePostedAt(JsonNodeModel $item): ?string
    {
        $reason = $item->node('reason');
        if (self::REPOST === $reason->type()) {
            return $reason->string('indexedAt');
        }
        $post = $item->node('post');

        return $post->node('record')->string('createdAt') ?? $post->string('indexedAt');
    }

    private static function withRepostAttribution(?string $html, JsonNodeModel $reason): ?string
    {
        if (self::REPOST !== $reason->type()) {
            return $html;
        }
        $reposter = $reason->node('by');

        $attribution = ShareAttribution::line(
            'Reposted by',
            BlueskyAuthor::name($reposter),
            BlueskyAuthor::profile($reposter),
        );

        return ($html ?? '') . $attribution;
    }

    private function __construct()
    {
    }
}
