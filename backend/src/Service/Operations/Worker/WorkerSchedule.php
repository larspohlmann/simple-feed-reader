<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The worker container's schedule, consumed by `messenger:consume scheduler_worker`.
 * Its entries are the `#[AsPeriodicTask]` classes in this module, appended by Symfony.
 */
#[AsSchedule('worker')]
final readonly class WorkerSchedule implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $schedulerStateCache,
    ) {
    }

    /**
     * stateful() is load-bearing: the consumer restarts hourly (--time-limit=3600), and an in-process checkpoint
     * re-anchors every entry at each start, so the daily one would never fire. The pool must outlive var/cache/prod.
     * Every task is a stateless sweep, so one catch-up firing suffices.
     */
    public function getSchedule(): Schedule
    {
        return new Schedule()
            ->stateful($this->schedulerStateCache)
            ->processOnlyLastMissedRun(true);
    }
}
