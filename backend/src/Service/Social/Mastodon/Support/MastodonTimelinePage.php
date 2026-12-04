<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon\Support;

use App\Entity\LinkCardContent;
use App\Entity\QuotedPostContent;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Social\Completion\Model\KnownSharesModel;
use App\Service\Social\Social\Model\TimelinePageModel;

/** A home or list timeline answer as entries, each reply naming its parent; a boost names none, so it stays listed. */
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
        $entries = [];
        $postsByGuid = [];
        $parentIds = [];
        foreach ($statuses as $status) {
            $entry = $isShown($status) ? MastodonStatusEntry::parse($status) : null;
            if (null === $entry) {
                continue;
            }
            $entries[] = $entry;
            $postsByGuid[$entry->guid] = MastodonStatusEntry::resolveOriginal($status);
            $parentId = MastodonStatusEntry::isBoost($status) ? null : $status->string('in_reply_to_id');
            if (null !== $parentId) {
                $parentIds[$entry->guid] = $parentId;
            }
        }

        return TimelinePageModel::fromEntries(
            $entries,
            self::buildKnownShares($postsByGuid),
            self::pickNewestId($statuses),
        )
            ->withUnresolvedParentIds($parentIds)
            ->withParentUrls(self::collectParentUrlsOnPage($parentIds, self::ownStatusesById($statuses)));
    }

    /**
     * @param array<string, string>        $parentIds by entry guid
     * @param array<string, JsonNodeModel> $byId
     *
     * @return array<string, string> each reply's parent web address, by entry guid, where the page holds the parent
     */
    private static function collectParentUrlsOnPage(array $parentIds, array $byId): array
    {
        return array_filter(array_map(
            static fn (string $parentId): ?string
                => isset($byId[$parentId]) ? MastodonStatusUrl::resolveUrl($byId[$parentId]) : null,
            $parentIds,
        ));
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
