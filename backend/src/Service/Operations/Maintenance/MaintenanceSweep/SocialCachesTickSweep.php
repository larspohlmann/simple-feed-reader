<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\PlannedTask;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Worker\PruneSocialCaches;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** Strato has no worker, so its external tick prunes the pools the worker's hourly task would. */
#[AsTaggedItem(index: 'socialCaches', priority: 2)]
final readonly class SocialCachesTickSweep implements MaintenanceSweepInterface
{
    public function __construct(
        private PruneSocialCaches $prune,
    ) {
    }

    public function run(\DateTimeImmutable $deadline): RunVerdict
    {
        return ($this->prune)()->runVerdict();
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::SocialCachePrune];
    }

    public function idleReport(): RunVerdict
    {
        return RunVerdict::NothingDue;
    }
}
