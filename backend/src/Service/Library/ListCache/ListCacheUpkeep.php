<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Service\Foundation\UserChanges\UserChanges;
use App\Service\Library\ListCache\Model\ListCacheTickReportModel;
use Psr\Clock\ClockInterface;

final readonly class ListCacheUpkeep
{
    public const int POOL_PRUNE_INTERVAL_SECONDS = 86400;

    public function __construct(
        private UserChanges $userChanges,
        private ListPageRebuilder $rebuilder,
        private ListCachePool $pool,
        private ListCacheKeys $keys,
        private ClockInterface $clock,
    ) {
    }

    public function runTick(\DateTimeImmutable $deadline): ListCacheTickReportModel
    {
        $prunedChanges = $this->userChanges->pruneExpired();
        $rebuild = $this->rebuilder->rebuildDirty($deadline);
        $this->prunePoolOnceADayBefore($deadline);

        return new ListCacheTickReportModel($rebuild, $prunedChanges);
    }

    private function prunePoolOnceADayBefore(\DateTimeImmutable $deadline): void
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

        $lastPrune = $this->pool->findValue($this->keys->poolPrunedKey());
        if (\is_int($lastPrune) && $now - $lastPrune < self::POOL_PRUNE_INTERVAL_SECONDS) {
            return;
        }

        $pruneablePool->prune();
        $this->pool->saveValue($this->keys->poolPrunedKey(), $now, self::POOL_PRUNE_INTERVAL_SECONDS);
    }
}
