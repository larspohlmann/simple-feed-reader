<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\PlannedTask;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Maintenance\MaintenanceSweep\DigestImagesTickSweep;
use App\Service\Operations\Worker\PruneDigestImages;
use App\Tests\Support\PruneableCachePool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class DigestImagesTickSweepTest extends TestCase
{
    private MockClock $clock;
    private PruneableCachePool $pool;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-26 12:00:00', 'UTC');
        $this->pool = new PruneableCachePool(clock: $this->clock);
    }

    public function testTheFirstTickPrunes(): void
    {
        self::assertSame(RunVerdict::Worked, $this->sweep($this->pool)->run($this->tickDeadline()));
        self::assertSame(1, $this->pool->prunes);
    }

    /** @return iterable<string, array{string, RunVerdict, int}> */
    public static function laterTicks(): iterable
    {
        yield 'the same day' => ['+23 hours', RunVerdict::NothingDue, 1];
        yield 'the next day' => ['+1 day +1 second', RunVerdict::Worked, 2];
    }

    #[DataProvider('laterTicks')]
    public function testOnePruneADay(string $later, RunVerdict $expected, int $prunes): void
    {
        $sweep = $this->sweep($this->pool);
        $sweep->run($this->tickDeadline());
        $this->clock->modify($later);

        self::assertSame($expected, $sweep->run($this->tickDeadline()));
        self::assertSame($prunes, $this->pool->prunes);
    }

    public function testAReachedDeadlineLeavesTheDayOpen(): void
    {
        $sweep = $this->sweep($this->pool);

        self::assertSame(RunVerdict::OutOfTime, $sweep->run($this->clock->now()));
        self::assertSame(0, $this->pool->prunes);
        self::assertSame(RunVerdict::Worked, $sweep->run($this->tickDeadline()));
    }

    public function testAFailedPruneIsRetriedOnlyTheNextDay(): void
    {
        $failing = new PruneableCachePool(prunesCleanly: false, clock: $this->clock);
        $sweep = $this->sweep($failing);

        $failed = $sweep->run($this->tickDeadline());
        $sameDay = $sweep->run($this->tickDeadline());

        self::assertSame([RunVerdict::Failed, RunVerdict::NothingDue], [$failed, $sameDay]);
        self::assertSame(1, $failing->prunes);
    }

    public function testTheTickSweepNamesItsTaskAndIdlesWithNothingDue(): void
    {
        $sweep = $this->sweep($this->pool);

        self::assertSame([PlannedTask::DigestImagePrune], $sweep->plannedTasks());
        self::assertSame(RunVerdict::NothingDue, $sweep->idleReport());
    }

    private function sweep(PruneableCachePool $pool): DigestImagesTickSweep
    {
        return new DigestImagesTickSweep(new PruneDigestImages($pool, new NullLogger()), $pool, $this->clock);
    }

    private function tickDeadline(): \DateTimeImmutable
    {
        return $this->clock->now()->modify('+150 seconds');
    }
}
