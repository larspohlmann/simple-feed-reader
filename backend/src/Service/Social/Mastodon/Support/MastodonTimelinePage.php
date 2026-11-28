<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon\Support;

use App\Entity\DiscussionCounts;
use App\Entity\LinkCardContent;
use App\Entity\QuotedPostContent;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Foundation\Text\Support\HtmlEscape;
use App\Service\Ingestion\Parser\Model\ParsedEntryMediaModel;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Parser\Model\ParsedMediaBundleModel;
use App\Service\Ingestion\Parser\Model\ParsedMediumModel;
use App\Service\Ingestion\Parser\Model\VisualMediaKind;
use App\Service\Ingestion\Parser\Support\DateParser;
use App\Service\Ingestion\Parser\Support\EntryTitle;
use App\Service\Outbound\Image\Model\DeclaredImageModel;
use App\Service\Social\Completion\Model\KnownSharesModel;
use App\Service\Social\Social\Model\TimelinePageModel;
use App\Service\Social\Social\Model\TimelineSelfReplyModel;
use App\Service\Social\Social\Support\ShareAttribution;

/** A home or list timeline answer as entries; a thread of the author's own replies on the page is handed on. */
final class MastodonTimelinePage
{
    /** @param list<JsonNodeModel> $statuses */
    public static function fromStatuses(array $statuses): TimelinePageModel
    {
        return self::buildPage($statuses, static fn (): bool => true);
    }

    /**
     * A home or list timeline lists a reply alone, so it keeps one only when it answers the account or its author.
     *
     * @param list<JsonNodeModel> $statuses
     */
    public static function fromTimelineStatuses(array $statuses, string $accountIdentity): TimelinePageModel
    {
        return self::buildPage(
            $statuses,
            static fn (JsonNodeModel $status): bool => self::isShown($status, $accountIdentity),
        );
    }

    /**
     * @param list<JsonNodeModel>           $statuses
     * @param \Closure(JsonNodeModel): bool $isShown
     */
    private static function buildPage(array $statuses, \Closure $isShown): TimelinePageModel
    {
        $byId = self::ownStatusesById($statuses);
        $entries = [];
        $selfReplies = [];
        $postsByGuid = [];
        foreach ($statuses as $status) {
            $entry = $isShown($status) ? self::parseEntry($status) : null;
            if (null === $entry) {
                continue;
            }
            $postsByGuid[$entry->guid] = self::resolveOriginal($status);
            $selfReply = self::detectSelfReply($status, $entry, $byId);
            if (null === $selfReply) {
                $entries[] = $entry;
                continue;
            }
            $selfReplies[] = $selfReply;
        }

        return TimelinePageModel::fromEntries(
            $entries,
            self::buildKnownShares($postsByGuid),
            self::pickNewestId($statuses),
        )
            ->withSelfReplies($selfReplies);
    }

    /**
     * @param list<JsonNodeModel> $statuses
     *
     * @return array<string, JsonNodeModel>
     */
    private static function ownStatusesById(array $statuses): array
    {
        $byId = [];
        foreach ($statuses as $status) {
            $id = $status->string('id');
            if (null !== $id && !self::isBoost($status)) {
                $byId[$id] = $status;
            }
        }

        return $byId;
    }

    private static function isShown(JsonNodeModel $status, string $accountIdentity): bool
    {
        $repliedTo = $status->string('in_reply_to_account_id');
        if (null === $repliedTo || $repliedTo === $status->node('account')->string('id')) {
            return true;
        }
        foreach ($status->nodes('mentions') as $mention) {
            if ($repliedTo === $mention->string('id')) {
                return $accountIdentity === MastodonAuthor::identity($mention);
            }
        }

        return false;
    }

    /** @param array<string, JsonNodeModel> $byId */
    private static function detectSelfReply(
        JsonNodeModel $status,
        ParsedEntryModel $entry,
        array $byId,
    ): ?TimelineSelfReplyModel {
        $parent = self::findOwnParent($status, $byId);
        if (null === $parent) {
            return null;
        }
        $root = self::findRoot($parent, $byId);
        $rootUri = $root?->string('uri');
        $parentUrl = MastodonStatusUrl::resolveUrl($parent);
        if (null === $root || null === $rootUri || null === $parentUrl || null !== $root->string('in_reply_to_id')) {
            return null;
        }

        return new TimelineSelfReplyModel($rootUri, $parentUrl, $entry, $status);
    }

    /** @param array<string, JsonNodeModel> $byId */
    private static function findRoot(JsonNodeModel $status, array $byId): ?JsonNodeModel
    {
        $visited = [];
        while (null !== $parent = self::findOwnParent($status, $byId)) {
            $id = $status->string('id') ?? '';
            if (isset($visited[$id])) {
                return null;
            }
            $visited[$id] = true;
            $status = $parent;
        }

        return $status;
    }

    /**
     * The post a status answers when its author answers themself and the post is on the page.
     *
     * @param array<string, JsonNodeModel> $byId
     */
    private static function findOwnParent(JsonNodeModel $status, array $byId): ?JsonNodeModel
    {
        $accountId = $status->node('account')->string('id');
        if (null === $accountId || $accountId !== $status->string('in_reply_to_account_id')) {
            return null;
        }

        return $byId[$status->string('in_reply_to_id') ?? ''] ?? null;
    }

    /** @param array<string, JsonNodeModel> $postsByGuid */
    private static function buildKnownShares(array $postsByGuid): KnownSharesModel
    {
        $cards = array_filter(array_map(
            static fn (JsonNodeModel $post): ?LinkCardContent => MastodonCard::fromNode($post->node('card')),
            $postsByGuid,
        ));
        $quotes = array_filter(array_map(
            static fn (JsonNodeModel $post): ?QuotedPostContent
                => MastodonQuotedStatus::fromQuote($post->node('quote')),
            $postsByGuid,
        ));

        $replied = array_filter(
            $postsByGuid,
            static fn (JsonNodeModel $post): bool => ($post->int('replies_count') ?? 0) > 0,
        );

        return KnownSharesModel::fromMastodonShares($cards, $quotes, array_keys($replied));
    }

    private static function parseEntry(JsonNodeModel $status): ?ParsedEntryModel
    {
        $post = self::resolveOriginal($status);
        $uri = $post->string('uri');
        $url = MastodonStatusUrl::resolveUrl($post);
        if (null === $uri || null === $url) {
            return null;
        }
        $body = self::buildBody($post);
        $account = $post->node('account');

        return (new ParsedEntryModel(
            guid: $uri,
            url: $url,
            headline: EntryTitle::buildHeadline(null, $body),
            author: MastodonAuthor::name($account),
            summary: null,
            contentHtml: self::withBoostAttribution($body, $status),
            publishedAt: DateParser::parse($status->string('created_at')),
            media: self::buildMedia($post->nodes('media_attachments')),
            authorUrl: MastodonAuthor::profile($account),
            authorAvatarUrl: MastodonAuthor::avatar($account),
            statedLanguage: $post->string('language'),
        ))->withDiscussionCounts(
            DiscussionCounts::fromCommentsAndLikes($post->int('replies_count'), $post->int('favourites_count')),
        );
    }

    public static function resolveOriginal(JsonNodeModel $status): JsonNodeModel
    {
        return self::isBoost($status) ? $status->node('reblog') : $status;
    }

    private static function isBoost(JsonNodeModel $status): bool
    {
        return null !== $status->node('reblog')->string('uri');
    }

    private static function buildBody(JsonNodeModel $post): ?string
    {
        $warning = $post->string('spoiler_text');
        $html = (null === $warning ? '' : sprintf('<p><strong>CW: %s</strong></p>', HtmlEscape::text($warning)))
            . ($post->string('content') ?? '');

        return '' === $html ? null : $html;
    }

    private static function withBoostAttribution(?string $body, JsonNodeModel $status): ?string
    {
        if (!self::isBoost($status)) {
            return $body;
        }
        $booster = $status->node('account');

        return ($body ?? '') . ShareAttribution::line(
            'Boosted by',
            MastodonAuthor::mention($booster) ?? MastodonAuthor::name($booster),
            MastodonAuthor::profile($booster),
        );
    }

    /** @param list<JsonNodeModel> $attachments */
    private static function buildMedia(array $attachments): ParsedEntryMediaModel
    {
        $media = MastodonAttachments::parseMedia($attachments);
        if ([] === $media) {
            return new ParsedEntryMediaModel();
        }

        return new ParsedEntryMediaModel(self::pickLeadImage($media), new ParsedMediaBundleModel($media));
    }

    /** @param list<ParsedMediumModel> $media */
    private static function pickLeadImage(array $media): ?DeclaredImageModel
    {
        foreach ($media as $medium) {
            if (VisualMediaKind::Image === $medium->kind) {
                return new DeclaredImageModel($medium->url, $medium->width, $medium->height);
            }
        }

        return null;
    }

    /** @param list<JsonNodeModel> $statuses */
    private static function pickNewestId(array $statuses): ?string
    {
        $newest = null;
        foreach ($statuses as $status) {
            $id = $status->string('id');
            if (null !== $id && (null === $newest || self::isHigherId($id, $newest))) {
                $newest = $id;
            }
        }

        return $newest;
    }

    /** Ids are digit strings that may outgrow an int: compare by length, then digit by digit. */
    public static function compareIds(string $id, string $other): int
    {
        return \strlen($id) <=> \strlen($other) ?: strcmp($id, $other);
    }

    private static function isHigherId(string $id, string $than): bool
    {
        return self::compareIds($id, $than) > 0;
    }

    private function __construct()
    {
    }
}
