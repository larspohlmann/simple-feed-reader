<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Outbound\Mail\Digest\Model\DigestAttempt;
use App\Service\Outbound\Mail\Digest\Model\DigestSweepReportModel;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[DataProvider('attempts')]
    public function testCountingAddsTheAttempt(DigestAttempt $attempt, DigestSweepReportModel $expected): void
    {
        self::assertEquals($expected, (new DigestSweepReportModel(4, 1, 2, 1))->counting($attempt));
    }

    /** @return iterable<string, array{DigestAttempt, DigestSweepReportModel}> */
    public static function attempts(): iterable
    {
        yield 'not due' => [DigestAttempt::NotDue, new DigestSweepReportModel(5, 1, 2, 1)];
        yield 'ineligible' => [DigestAttempt::Ineligible, new DigestSweepReportModel(5, 1, 2, 1)];
        yield 'nothing to report' => [DigestAttempt::NothingToReport, new DigestSweepReportModel(5, 1, 3, 1)];
        yield 'send failed' => [DigestAttempt::SendFailed, new DigestSweepReportModel(5, 1, 2, 1)];
        yield 'sent' => [DigestAttempt::Sent, new DigestSweepReportModel(5, 2, 2, 1)];
        yield 'errored' => [DigestAttempt::Errored, new DigestSweepReportModel(5, 1, 2, 2)];
    }
}
