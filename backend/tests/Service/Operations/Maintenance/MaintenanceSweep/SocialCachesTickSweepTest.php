<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\PlannedTask;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Maintenance\MaintenanceSweep\SocialCachesTickSweep;
use App\Service\Operations\Worker\PruneSocialCaches;
use App\Tests\Support\PruneableCachePool;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SocialCachesTickSweepTest extends KernelTestCase
{
    public function testTheTickSweepNamesItsTask(): void
    {
        self::assertSame([PlannedTask::SocialCachePrune], $this->sweep()->plannedTasks());
    }

    public function testTheTickRunsThePruneAndReportsItsVerdict(): void
    {
        $pool = new PruneableCachePool();
        self::getContainer()->set(
            PruneSocialCaches::class,
            new PruneSocialCaches($pool, $pool, $pool, $pool, new NullLogger()),
        );

        self::assertSame(RunVerdict::Worked, $this->sweep()->run(new \DateTimeImmutable('+1 minute')));
        self::assertSame(4, $pool->prunes);
    }

    public function testAnIdleTickReportsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, $this->sweep()->idleReport());
    }

    private function sweep(): SocialCachesTickSweep
    {
        $sweep = self::getContainer()->get(SocialCachesTickSweep::class);
        self::assertInstanceOf(SocialCachesTickSweep::class, $sweep);

        return $sweep;
    }
}
