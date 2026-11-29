<?php

declare(strict_types=1);

namespace App\Service\Library\Subscription\Pass;

use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Service\Library\Subscription\Model\BulkSkipReason;
use App\Service\Library\Subscription\Model\BulkSubscribeItemModel;
use App\Service\Library\Subscription\Model\BulkSubscribeResultModel;

final class BulkSubscribeBatch
{
    private BulkSubscribeResultModel $result;

    /** @var array<string, Subscription> keyed by the item's feed URL: a URL listed twice subscribes once */
    private array $subscriptionsByUrl = [];

    /** @var array<int, true> keyed by id: the feeds of the batch stored before it, which may hold entries already */
    private array $storedFeedIds = [];

    /** @var array<string, Tag> keyed by lowercased name: items naming one tag share one unflushed row */
    private array $tagsByName = [];

    public function __construct(
        /** @noinspection AutowireWrongClass Built with new, never autowired */
        public readonly User $user,
        private int $room,
        public readonly BulkSubscribePositions $positions,
        public readonly BulkSubscribeTagTree $tagTree,
        /** @var \Closure(self, Subscription, BulkSubscribeItemModel): void */
        private readonly \Closure $tagger,
    ) {
        $this->result = new BulkSubscribeResultModel();
    }

    public function result(): BulkSubscribeResultModel
    {
        return $this->result;
    }

    public function tag(Subscription $subscription, BulkSubscribeItemModel $item): void
    {
        ($this->tagger)($this, $subscription, $item);
    }

    public function hasSubscribed(string $url): bool
    {
        return isset($this->subscriptionsByUrl[$url]);
    }

    public function isFull(): bool
    {
        return $this->room <= 0;
    }

    public function tagNamed(string $name): ?Tag
    {
        return $this->tagsByName[mb_strtolower($name)] ?? null;
    }

    public function rememberTag(string $name, Tag $tag): void
    {
        $this->tagsByName[mb_strtolower($name)] = $tag;
    }

    public function rememberNewTag(string $name, Tag $tag): void
    {
        $this->rememberTag($name, $tag);
        $this->tagTree->add($tag);
        $this->result = $this->result->with(tagsCreated: [$tag]);
    }

    public function countSkipped(BulkSkipReason $reason): void
    {
        $this->result = match ($reason) {
            BulkSkipReason::Invalid => $this->result->with(invalid: 1),
            BulkSkipReason::AlreadySubscribed => $this->result->with(alreadySubscribed: 1),
            BulkSkipReason::OverLimit => $this->result->with(skippedOverLimit: 1),
        };
    }

    /** @return list<int> */
    public function storedFeedIds(): array
    {
        return array_keys($this->storedFeedIds);
    }

    public function rememberStoredFeed(Feed $feed): void
    {
        $this->storedFeedIds[$feed->requireId()] = true;
    }

    public function recordSubscribed(string $url, Subscription $subscription): void
    {
        $this->subscriptionsByUrl[$url] = $subscription;
        --$this->room;
        $this->result = $this->result->with(imported: 1);
    }
}
