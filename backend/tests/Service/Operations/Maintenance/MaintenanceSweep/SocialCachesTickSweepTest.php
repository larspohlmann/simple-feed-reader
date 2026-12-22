<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\PlannedTask;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Maintenance\MaintenanceSweep\SocialCachesTickSweep;
use App\Service\Operations\Worker\PruneSocialCaches;
use App\Service\Social\Media\StagedVideoStore;
use App\Tests\Support\BuildsVideoStaging;
use App\Tests\Support\PruneableCachePool;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class SocialCachesTickSweepTest extends KernelTestCase
{
    use BuildsVideoStaging;

    public function testTheTickSweepNamesItsTask(): void
    {
        self::assertSame([PlannedTask::SocialCachePrune], $this->sweep()->plannedTasks());
    }

    public function testTheTickRunsThePruneAndReportsItsVerdict(): void
    {
        $pool = new PruneableCachePool();
        self::getContainer()->set(
            PruneSocialCaches::class,
            new PruneSocialCaches($pool, $pool, $pool, $pool, $this->emptyVideoStore(), new NullLogger()),
        );

        self::assertSame(RunVerdict::Worked, $this->sweep()->run(new \DateTimeImmutable('+1 minute')));
        self::assertSame(4, $pool->prunes);
    }

    public function testAnIdleTickReportsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, $this->sweep()->idleReport());
    }

    private function emptyVideoStore(): StagedVideoStore
    {
        return $this->videoStore(self::videoDirectory(), new MockClock());
    }

    private function sweep(): SocialCachesTickSweep
    {
        $sweep = self::getContainer()->get(SocialCachesTickSweep::class);
        self::assertInstanceOf(SocialCachesTickSweep::class, $sweep);

        return $sweep;
    }
}
