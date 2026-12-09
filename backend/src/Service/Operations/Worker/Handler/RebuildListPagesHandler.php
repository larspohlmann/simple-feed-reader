<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker\Handler;

use App\Service\Library\ListCache\ListCacheUpkeep;
use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Operations\Worker\Message\RebuildListPages;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RebuildListPagesHandler
{
    public function __construct(
        private ListPageRebuilder $rebuilder,
        private ListCacheUpkeep $upkeep,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RebuildListPages $message): void
    {
        $deadline = $this->clock->now()->modify(\sprintf('+%d seconds', ListPageRebuilder::WORKER_BUDGET_SECONDS));
        $this->upkeep->pruneChangeLog();
        $this->rebuilder->rebuildDirty($deadline);
        $this->upkeep->prunePoolOnceADayBefore($deadline);
    }
}
