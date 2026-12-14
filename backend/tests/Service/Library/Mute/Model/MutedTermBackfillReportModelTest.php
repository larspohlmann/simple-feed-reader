<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Library\Mute\Model\MutedTermBackfillReportModel;
use PHPUnit\Framework\TestCase;

final class MutedTermBackfillReportModelTest extends TestCase
{
    public function testSweptTermsAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new MutedTermBackfillReportModel(2, 10, 1, false))->runVerdict());
    }

    public function testNoTermsSweptIsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, MutedTermBackfillReportModel::none()->runVerdict());
    }
}
