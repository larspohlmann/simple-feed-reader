<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\PlannedTask;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Worker\PruneDigestImages;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Target;

/** Strato has no worker, so its external tick does the worker's daily prune; a failed attempt counts as the day's. */
#[AsTaggedItem(index: 'digestImages', priority: 0)]
final readonly class DigestImagesTickSweep implements MaintenanceSweepInterface
{
    private const string PRUNED_KEY = 'pruned';
    private const int ONE_DAY_SECONDS = 86400;

    public function __construct(
        private PruneDigestImages $prune,
        #[Target('digest.image.cache')]
        private CacheItemPoolInterface $digestImages,
        private ClockInterface $clock,
    ) {
    }

    public function run(\DateTimeImmutable $deadline): RunVerdict
    {
        $prunedToday = $this->digestImages->getItem(self::PRUNED_KEY);
        if ($prunedToday->isHit()) {
            return RunVerdict::NothingDue;
        }
        if ($this->clock->now() >= $deadline) {
            return RunVerdict::OutOfTime;
        }
        $this->digestImages->save($prunedToday->set(true)->expiresAfter(self::ONE_DAY_SECONDS));

        return ($this->prune)();
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::DigestImagePrune];
    }

    public function idleReport(): RunVerdict
    {
        return RunVerdict::NothingDue;
    }
}
