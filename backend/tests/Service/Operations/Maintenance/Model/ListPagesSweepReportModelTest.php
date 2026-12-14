<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Maintenance\Model\ListPagesSweepReportModel;
use PHPUnit\Framework\TestCase;

final class ListPagesSweepReportModelTest extends TestCase
{
    public function testRebuiltUsersAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new ListPagesSweepReportModel(2, 1, 0))->runVerdict());
    }

    public function testOnlyDeferredUsersIsOutOfTime(): void
    {
        self::assertSame(RunVerdict::OutOfTime, (new ListPagesSweepReportModel(0, 3, 0))->runVerdict());
    }

    public function testOnlyPrunedChangesIsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, (new ListPagesSweepReportModel(0, 0, 5))->runVerdict());
    }
}
