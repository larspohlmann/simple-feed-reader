<?php

declare(strict_types=1);

namespace App\Repository;

use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Enum\ListOrder;
use App\Exception\ValidationException;
use App\Pagination\EntryCursor;

final readonly class EntryQuery
{
    public const int DEFAULT_LIMIT = 50;
    public const int MAX_LIMIT = 100;

    /**
     * The page size a requested limit becomes; every keyset query applies it at construction. `EntryPage::from()`
     * judges a full page against that size, so a second spelling of the clamp drops `nextCursor` at a boundary.
     */
    public static function clampLimit(int $limit): int
    {
        return max(1, min($limit, self::MAX_LIMIT));
    }

    /** The effective page size — already clamped, never the raw request value. */
    public int $limit;

    public ?LabelScope $labelScope;

    public bool $unreadOnly;

    public bool $mutedOnly;

    /** Whether the list holds one network's posts only, which list by publish time (#3326). */
    public bool $listsNetworkPosts;

    /** The one rule whose muted entries a muted list narrows to (#2649); null lists every rule's. */
    public ?int $mutedRuleId;

    public function __construct(
        public int $userId,
        public EntryView $view = EntryView::All,
        public ?int $subscriptionId = null,
        public ?int $tagId = null,
        public ?EntryCursor $cursor = null,
        int $limit = self::DEFAULT_LIMIT,
        public ListOrder $order = ListOrder::NewestFirst,
        public ?NetworkScope $networkScope = null,
        public ?FeedGroup $feedGroup = null,
    ) {
        if ($view === EntryView::ForYou) {
            throw new \LogicException('The for-you feed pages through ForYouFeedQuery, never an EntryQuery.');
        }
        $this->limit = self::clampLimit($limit);
        $this->labelScope = null;
        $this->unreadOnly = false;
        $this->mutedOnly = false;
        $this->mutedRuleId = null;
        $this->listsNetworkPosts = $networkScope !== null;
    }

    public function ordering(): EntryListOrdering
    {
        $sort = $this->isOrderedByPostTime()
            ? EntryListSort::PostedAt
            : EntryListSort::forView($this->view, $this->labelScope);

        return new EntryListOrdering($sort, $this->order);
    }

    public function hidesExcludedFeeds(): bool
    {
        if ($this->subscriptionId !== null || $this->isNarrowed()) {
            return false;
        }

        return $this->view->isChronological();
    }

    /**
     * A chronological list spanning many feeds, a tag's subset included (#1040, unlike hidesExcludedFeeds())
     * but not one subscription: the only shape that gains from driving the join from `entry` and its
     * effective-date index.
     */
    public function isDateOrderedFanIn(): bool
    {
        return $this->subscriptionId === null && $this->isDateOrdered();
    }

    /** One subscription's chronological list, the shape that walks that feed's roots by index. */
    public function isDateOrderedSubscription(): bool
    {
        return $this->subscriptionId !== null && $this->isDateOrdered();
    }

    #[\NoDiscard]
    public function inAllView(): self
    {
        return clone($this, ['view' => EntryView::All]);
    }

    #[\NoDiscard]
    public function withLabelScope(LabelScope $scope): self
    {
        return clone($this, ['labelScope' => $scope]);
    }

    #[\NoDiscard]
    public function withUnreadOnly(): self
    {
        return clone($this, ['unreadOnly' => true]);
    }

    #[\NoDiscard]
    public function withNetworkPosts(): self
    {
        return clone($this, ['listsNetworkPosts' => true]);
    }

    #[\NoDiscard]
    public function withMutedOnly(): self
    {
        return clone($this, ['mutedOnly' => true]);
    }

    #[\NoDiscard]
    public function withMutedRule(?int $ruleId): self
    {
        return clone($this, ['mutedRuleId' => $ruleId]);
    }

    #[\NoDiscard]
    public function withoutReadFilter(): self
    {
        $readAndUnread = $this->view === EntryView::Unread ? $this->inAllView() : $this;

        return clone($readAndUnread, ['unreadOnly' => false]);
    }

    public function allowsMutedListing(): bool
    {
        return $this->view->allowsMutedListing() && $this->subscriptionId === null && !$this->isNarrowed();
    }

    /**
     * @throws ValidationException when the list is not all items, read or not
     */
    public function requireMutedListing(): self
    {
        if (!$this->allowsMutedListing()) {
            throw new ValidationException(['muted' => [EntryView::MUTED_LISTING_RULE]]);
        }

        return $this;
    }

    public function isNarrowed(): bool
    {
        return $this->tagId !== null || $this->networkScope !== null || $this->feedGroup !== null;
    }

    private function isDateOrdered(): bool
    {
        return $this->view->isChronological() && !$this->listsNetworkPosts;
    }

    private function isOrderedByPostTime(): bool
    {
        return $this->view->isChronological() && $this->listsNetworkPosts;
    }
}
