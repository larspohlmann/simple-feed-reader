<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker\Handler;

use App\Service\Library\ListCache\ListCacheUpkeep;
use App\Service\Operations\Worker\Message\RebuildListPages;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RebuildListPagesHandler
{
    private const int BUDGET_SECONDS = 50;

    public function __construct(
        private ListCacheUpkeep $upkeep,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RebuildListPages $message): void
    {
        $this->upkeep->runTick($this->clock->now()->modify(\sprintf('+%d seconds', self::BUDGET_SECONDS)));
    }
}
