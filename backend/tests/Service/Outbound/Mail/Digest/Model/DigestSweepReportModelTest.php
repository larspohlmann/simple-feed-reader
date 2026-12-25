<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Outbound\Mail\Digest\Model\DigestSweepReportModel;
use PHPUnit\Framework\TestCase;

final class DigestSweepReportModelTest extends TestCase
{
    public function testSentDigestsAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new DigestSweepReportModel(2, 1, 0))->runVerdict());
    }

    public function testOnlyEmptyDigestsSkippedIsWorked(): void
    {
        self::assertSame(RunVerdict::Worked, (new DigestSweepReportModel(2, 0, 2))->runVerdict());
    }

    public function testAnErroredReaderFailsTheRunWhateverElseWasSent(): void
    {
        self::assertSame(RunVerdict::Failed, (new DigestSweepReportModel(2, 1, 0, 1))->runVerdict());
    }

    public function testNoDigestsIsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, DigestSweepReportModel::none()->runVerdict());
    }
}
