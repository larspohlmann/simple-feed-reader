<?php

declare(strict_types=1);

namespace App\Tests\Service\Foundation\RunVerdict\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RunVerdictTest extends TestCase
{
    public function testWorkDoneIsWorked(): void
    {
        self::assertSame(RunVerdict::Worked, RunVerdict::fromWorkDone(3));
    }

    public function testNoWorkIsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, RunVerdict::fromWorkDone(0));
    }

    #[DataProvider('workAndTimeCases')]
    public function testWorkDoneAndLeftForTimeIsOutOfTimeOnlyWhenNothingWasDoneAndWorkWasLeft(
        int $workDone,
        int $leftForTime,
        RunVerdict $expected,
    ): void {
        self::assertSame($expected, RunVerdict::fromWorkDoneAndLeftForTime($workDone, $leftForTime));
    }

    /** @return iterable<string, array{int, int, RunVerdict}> */
    public static function workAndTimeCases(): iterable
    {
        yield 'nothing done, work left' => [0, 1, RunVerdict::OutOfTime];
        yield 'nothing done, nothing left' => [0, 0, RunVerdict::NothingDue];
        yield 'work done, work left' => [1, 4, RunVerdict::Worked];
        yield 'work done, nothing left' => [2, 0, RunVerdict::Worked];
    }

    #[DataProvider('keptUpCases')]
    public function testKeptUpHoldsForWorkedAndNothingDueOnly(RunVerdict $verdict, bool $expected): void
    {
        self::assertSame($expected, $verdict->isKeptUp());
    }

    /** @return iterable<string, array{RunVerdict, bool}> */
    public static function keptUpCases(): iterable
    {
        yield 'worked' => [RunVerdict::Worked, true];
        yield 'nothing due' => [RunVerdict::NothingDue, true];
        yield 'out of time' => [RunVerdict::OutOfTime, false];
        yield 'failed' => [RunVerdict::Failed, false];
    }

    public function testAVerdictIsItsOwnReport(): void
    {
        self::assertSame(RunVerdict::OutOfTime, RunVerdict::OutOfTime->runVerdict());
    }
}
