<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlannedTaskRunTest extends TestCase
{
    #[DataProvider('unfinishedCases')]
    public function testARunIsUnfinishedWhenItStartedAfterItsLastFinish(
        ?string $startedAt,
        ?string $finishedAt,
        bool $expected,
    ): void {
        $run = new PlannedTaskRun(PlannedTask::Refresh, PlannedTaskDriver::Scheduler);
        self::stamp($run, 'startedAt', $startedAt);
        self::stamp($run, 'finishedAt', $finishedAt);

        self::assertSame($expected, $run->isUnfinished());
    }

    /** @return iterable<string, array{?string, ?string, bool}> */
    public static function unfinishedCases(): iterable
    {
        yield 'never started' => [null, null, false];
        yield 'started, never finished' => ['2026-12-14 10:00:00', null, true];
        yield 'started after the last finish' => ['2026-12-14 10:05:00', '2026-12-14 10:00:02', true];
        yield 'finished after the start' => ['2026-12-14 10:00:00', '2026-12-14 10:00:02', false];
        yield 'finished at the moment it started' => ['2026-12-14 10:00:00', '2026-12-14 10:00:00', false];
    }

    private static function stamp(PlannedTaskRun $run, string $field, ?string $at): void
    {
        (new \ReflectionProperty(PlannedTaskRun::class, $field))->setValue(
            $run,
            $at === null ? null : new \DateTimeImmutable($at),
        );
    }
}
