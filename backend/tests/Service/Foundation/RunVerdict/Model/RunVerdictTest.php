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

    #[DataProvider('keptUpCases')]
    public function testKeptUpHoldsForWorkedAndNothingDueOnly(RunVerdict $verdict, bool $expected): void
    {
        self::assertSame($expected, $verdict->keptUp());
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
