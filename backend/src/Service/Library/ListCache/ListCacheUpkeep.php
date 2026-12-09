<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Service\Foundation\UserChanges\UserChanges;
use Psr\Clock\ClockInterface;

final readonly class ListCacheUpkeep
{
    public const int POOL_PRUNE_INTERVAL_SECONDS = 86400;

    private const string POOL_PRUNED = 'pool-pruned';

    public function __construct(
        private UserChanges $userChanges,
        private ListCachePool $pool,
        private ListCacheKeys $keys,
        private ClockInterface $clock,
    ) {
    }

    /** @return int the changes pruned */
    public function pruneChangeLog(): int
    {
        $cutoff = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))
            ->modify(\sprintf('-%d seconds', UserChanges::RETENTION_SECONDS));

        return $this->userChanges->pruneOlderThan($cutoff);
    }

    public function prunePoolOnceADayBefore(\DateTimeImmutable $deadline): void
    {
        $now = $this->clock->now();
        if ($now < $deadline) {
            $this->prunePoolOnceADay($now->getTimestamp());
        }
    }

    private function prunePoolOnceADay(int $now): void
    {
        $pruneablePool = $this->pool->findPruneablePool();
        if ($pruneablePool === null) {
            return;
        }

        $marker = $this->pool->readItem($this->keys->formatKey(self::POOL_PRUNED));
        $lastPrune = $marker?->get();
        if ($marker === null || (\is_int($lastPrune) && $now - $lastPrune < self::POOL_PRUNE_INTERVAL_SECONDS)) {
            return;
        }

        $pruneablePool->prune();
        $this->pool->saveItem($marker->set($now)->expiresAfter(self::POOL_PRUNE_INTERVAL_SECONDS));
    }
}
