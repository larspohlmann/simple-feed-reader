<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Library\EpubExport\Model\EpubExportSweepReportModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EpubExportSweepReportModelTest extends TestCase
{
    #[DataProvider('reports')]
    public function testItsVerdict(EpubExportSweepReportModel $report, RunVerdict $expected): void
    {
        self::assertSame($expected, $report->runVerdict());
    }

    /** @return iterable<string, array{EpubExportSweepReportModel, RunVerdict}> */
    public static function reports(): iterable
    {
        yield 'nothing waited' => [EpubExportSweepReportModel::none(), RunVerdict::NothingDue];
        yield 'steps done' => [new EpubExportSweepReportModel(2, 0), RunVerdict::Worked];
        yield 'steps done, more left' => [new EpubExportSweepReportModel(2, 0, 1), RunVerdict::Worked];
        yield 'no time for a step' => [new EpubExportSweepReportModel(0, 0, 1), RunVerdict::OutOfTime];
        yield 'a crash after other steps' => [new EpubExportSweepReportModel(3, 1, 0, true), RunVerdict::Failed];
    }
}
