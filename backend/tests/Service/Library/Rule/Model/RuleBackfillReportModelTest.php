<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Library\Rule\Model\RuleBackfillReportModel;
use PHPUnit\Framework\TestCase;

final class RuleBackfillReportModelTest extends TestCase
{
    public function testSweptRulesAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new RuleBackfillReportModel(2, 10, 1, false))->runVerdict());
    }

    public function testNoRulesSweptIsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, RuleBackfillReportModel::none()->runVerdict());
    }
}
