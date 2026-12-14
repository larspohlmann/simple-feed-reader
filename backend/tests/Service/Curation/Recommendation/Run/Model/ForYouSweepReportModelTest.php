<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Recommendation\Run\Model;

use App\Service\Curation\Recommendation\Run\Model\ForYouSweepReportModel;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use PHPUnit\Framework\TestCase;

final class ForYouSweepReportModelTest extends TestCase
{
    public function testAdvancedProfileRunIsWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new ForYouSweepReportModel(0, 0, 1, 0, 1, 1))->runVerdict());
    }

    public function testStartedRunIsWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new ForYouSweepReportModel(1, 0, 1))->runVerdict());
    }

    public function testActiveRunsWithoutProgressAreNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, (new ForYouSweepReportModel(0, 0, 3, 0, 0, 2))->runVerdict());
    }

    public function testOnlyAdvancedRunsAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new ForYouSweepReportModel(0, 1, 1))->runVerdict());
    }

    public function testOnlyStartedProfileRunsAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new ForYouSweepReportModel(0, 0, 1, 1, 0, 1))->runVerdict());
    }
}
