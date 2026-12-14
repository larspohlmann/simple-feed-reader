<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\YourStream\Model;

use App\Service\Curation\YourStream\Model\YourStreamWordSweepReportModel;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use PHPUnit\Framework\TestCase;

final class YourStreamWordSweepReportModelTest extends TestCase
{
    public function testBuiltWordsAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new YourStreamWordSweepReportModel(3, 1, 1, 0))->runVerdict());
    }

    public function testDueWordsUntouchedIsOutOfTime(): void
    {
        self::assertSame(RunVerdict::OutOfTime, YourStreamWordSweepReportModel::forDue(4)->runVerdict());
    }

    public function testNothingDueIsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, YourStreamWordSweepReportModel::none()->runVerdict());
    }

    public function testOnlyBuiltWordsAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new YourStreamWordSweepReportModel(3, 0, 1, 0))->runVerdict());
    }

    public function testOnlyFailedWordsAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new YourStreamWordSweepReportModel(3, 0, 0, 1))->runVerdict());
    }
}
