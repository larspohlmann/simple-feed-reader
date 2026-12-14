<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\YourStream\Model;

use App\Service\Curation\YourStream\Model\YourStreamSweepReportModel;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class YourStreamSweepReportModelTest extends TestCase
{
    /** @return iterable<string, array{YourStreamSweepReportModel, RunVerdict}> */
    public static function reports(): iterable
    {
        yield 'entries scanned' => [new YourStreamSweepReportModel(2, 10, 1, true, false), RunVerdict::Worked];
        yield 'scanned and then out of time' => [
            new YourStreamSweepReportModel(2, 10, 1, false, true),
            RunVerdict::Worked,
        ];
        yield 'users caught up without entries' => [
            new YourStreamSweepReportModel(2, 0, 0, true, false),
            RunVerdict::Worked,
        ];
        yield 'no users and caught up' => [
            new YourStreamSweepReportModel(0, 0, 0, true, false),
            RunVerdict::NothingDue,
        ];
        yield 'stopped for time before any entry' => [
            new YourStreamSweepReportModel(2, 0, 0, false, true),
            RunVerdict::OutOfTime,
        ];
        yield 'a failed first chunk' => [
            new YourStreamSweepReportModel(2, 0, 0, false, false),
            RunVerdict::Failed,
        ];
    }

    #[DataProvider('reports')]
    public function testTheRunVerdict(YourStreamSweepReportModel $report, RunVerdict $expected): void
    {
        self::assertSame($expected, $report->runVerdict());
    }
}
