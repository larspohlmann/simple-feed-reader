<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Enum\ListOrder;
use App\Enum\NetworkFeedKind;
use App\Enum\SocialNetwork;
use App\Repository\EntryQuery;
use App\Repository\NetworkScope;

/** The user-independent, order-independent part of a cacheable first page of the entry list. */
final readonly class ListViewModel
{
    private const string PAGE_KEY_SEPARATOR = '|';
    private const string KEY_PATTERN = '/^v=([a-z-]+);s=(\d*);t=(\d*);g=([a-z]*);n=([a-z]*)(?::([a-z]+))?$/';

    private function __construct(
        public EntryView $view,
        public ?int $subscriptionId,
        public ?int $tagId,
        public ?SocialNetwork $network,
        public ?NetworkFeedKind $networkFeedKind,
        public ?FeedGroup $feedGroup,
    ) {
    }

    public static function fromQuery(EntryQuery $query): ?self
    {
        if (!self::isCacheable($query)) {
            return null;
        }

        return new self(
            $query->view,
            $query->subscriptionId,
            $query->tagId,
            $query->networkScope?->network,
            $query->networkScope?->feedKind,
            $query->feedGroup,
        );
    }

    /**
     * @throws \InvalidArgumentException when the key is not one toKey() wrote
     */
    public static function fromKey(string $key): self
    {
        return self::tryFromKey($key) ?? throw self::buildMalformedKeyException($key);
    }

    public static function tryFromKey(string $key): ?self
    {
        if (preg_match(self::KEY_PATTERN, $key, $parts) !== 1) {
            return null;
        }

        $view = EntryView::tryFrom($parts[1]);
        $feedGroup = $parts[4] === '' ? null : FeedGroup::tryFrom($parts[4]);
        $network = self::parseNetwork($parts[5], $parts[6] ?? '');
        if ($view === null || ($parts[4] !== '' && $feedGroup === null) || $network === null) {
            return null;
        }

        return new self(
            $view,
            $parts[2] === '' ? null : (int) $parts[2],
            $parts[3] === '' ? null : (int) $parts[3],
            $network[0],
            $network[1],
            $feedGroup,
        );
    }

    /**
     * @throws \InvalidArgumentException when the key is not one formatPageKey() wrote
     */
    public static function fromPageKey(string $pageKey): self
    {
        $separator = strrpos($pageKey, self::PAGE_KEY_SEPARATOR);
        if ($separator === false || ListOrder::tryFrom(substr($pageKey, $separator + 1)) === null) {
            throw self::buildMalformedKeyException($pageKey);
        }

        return self::fromKey(substr($pageKey, 0, $separator));
    }

    public function toKey(): string
    {
        return sprintf(
            'v=%s;s=%s;t=%s;g=%s;n=%s',
            $this->view->value,
            $this->subscriptionId,
            $this->tagId,
            $this->feedGroup?->value,
            $this->formatNetworkScope(),
        );
    }

    public static function formatViewPageKey(string $viewKey, ListOrder $order): string
    {
        return $viewKey . self::PAGE_KEY_SEPARATOR . $order->value;
    }

    public function formatPageKey(ListOrder $order): string
    {
        return self::formatViewPageKey($this->toKey(), $order);
    }

    public function toQuery(int $userId, ListOrder $order): EntryQuery
    {
        return new EntryQuery(
            $userId,
            $this->view,
            $this->subscriptionId,
            $this->tagId,
            null,
            EntryQuery::MAX_LIMIT,
            $order,
            $this->buildNetworkScope(),
            $this->feedGroup,
        );
    }

    public function isUnreadView(): bool
    {
        return $this->view === EntryView::Unread;
    }

    private static function isCacheable(EntryQuery $query): bool
    {
        return $query->cursor === null
            && $query->limit === EntryQuery::MAX_LIMIT
            && ($query->view === EntryView::All || $query->view === EntryView::Unread)
            && $query->labelScope === null
            && !$query->mutedOnly;
    }

    /**
     * @return array{?SocialNetwork, ?NetworkFeedKind}|null null when either part is not one formatNetworkScope() wrote
     */
    private static function parseNetwork(string $network, string $feedKind): ?array
    {
        $socialNetwork = $network === '' ? null : SocialNetwork::tryFrom($network);
        $kind = $feedKind === '' ? null : NetworkFeedKind::tryFrom($feedKind);
        $isUnknown = ($network !== '' && $socialNetwork === null)
            || ($feedKind !== '' && $kind === null)
            || ($socialNetwork === null && $kind !== null);

        return $isUnknown ? null : [$socialNetwork, $kind];
    }

    private static function buildMalformedKeyException(string $key): \InvalidArgumentException
    {
        return new \InvalidArgumentException(sprintf('Malformed list key "%s".', $key));
    }

    private function buildNetworkScope(): ?NetworkScope
    {
        if ($this->network === null) {
            return null;
        }

        return match ($this->networkFeedKind) {
            null => NetworkScope::whole($this->network),
            NetworkFeedKind::Profile => NetworkScope::profiles($this->network),
            NetworkFeedKind::Search => NetworkScope::searches($this->network),
        };
    }

    private function formatNetworkScope(): string
    {
        if ($this->network === null) {
            return '';
        }

        return $this->network->value . ($this->networkFeedKind === null ? '' : ':' . $this->networkFeedKind->value);
    }
}
