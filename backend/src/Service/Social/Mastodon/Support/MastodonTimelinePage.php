<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon\Support;

use App\Entity\LinkCardContent;
use App\Entity\QuotedPostContent;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Social\Completion\Model\KnownSharesModel;
use App\Service\Social\Social\Model\TimelinePageModel;
use App\Service\Social\Social\Model\TimelineSelfReplyModel;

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
            $entry = $isShown($status) ? MastodonStatusEntry::parse($status) : null;
            if (null === $entry) {
                continue;
            }
            $postsByGuid[$entry->guid] = MastodonStatusEntry::resolveOriginal($status);
            $selfReply = self::detectSelfReply($status, $entry, $byId);
            if (null === $selfReply) {
                $entries[] = $entry;
                continue;
            }
            $selfReplies[] = $selfReply;
        }

        $parentUrls = self::collectParentUrlsOnPage($entries, $byId);

        return TimelinePageModel::fromEntries(
            $entries,
            self::buildKnownShares($postsByGuid),
            self::pickNewestId($statuses),
        )
            ->withSelfReplies($selfReplies)
            ->withReplyParents($parentUrls)
            ->withUnresolvedReplyParents(self::collectParentsOffPage($entries, $parentUrls));
    }

    /**
     * @param list<ParsedEntryModel>       $entries
     * @param array<string, JsonNodeModel> $byId
     *
     * @return array<string, string> each reply's parent web address, by entry guid, where the page holds the parent
     */
    private static function collectParentUrlsOnPage(array $entries, array $byId): array
    {
        $parentUrls = [];
        foreach ($entries as $entry) {
            $parent = $byId[$entry->discussion->replyParent ?? ''] ?? null;
            $parentUrl = null === $parent ? null : MastodonStatusUrl::resolveUrl($parent);
            if (null !== $parentUrl) {
                $parentUrls[$entry->guid] = $parentUrl;
            }
        }

        return $parentUrls;
    }

    /**
     * @param list<ParsedEntryModel> $entries
     * @param array<string, string>  $parentUrls
     *
     * @return array<string, string>
     */
    private static function collectParentsOffPage(array $entries, array $parentUrls): array
    {
        $offPage = [];
        foreach ($entries as $entry) {
            if (null !== $entry->discussion->replyParent && !isset($parentUrls[$entry->guid])) {
                $offPage[$entry->guid] = $entry->discussion->replyParent;
            }
        }

        return $offPage;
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
            if (null !== $id && !MastodonStatusEntry::isBoost($status)) {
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

    /** @param list<JsonNodeModel> $statuses */
    private static function pickNewestId(array $statuses): ?string
    {
        $ids = array_values(array_filter(
            array_map(static fn (JsonNodeModel $status): ?string => $status->string('id'), $statuses),
            \is_string(...),
        ));

        return [] === $ids ? null : MastodonIds::newest($ids);
    }

    private function __construct()
    {
    }
}
