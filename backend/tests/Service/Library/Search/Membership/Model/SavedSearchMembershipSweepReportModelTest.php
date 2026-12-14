<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search\Membership\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Library\Search\Membership\Model\SavedSearchMembershipSweepReportModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SavedSearchMembershipSweepReportModelTest extends TestCase
{
    /** @return iterable<string, array{SavedSearchMembershipSweepReportModel, RunVerdict}> */
    public static function reports(): iterable
    {
        yield 'entries scanned' => [
            new SavedSearchMembershipSweepReportModel(2, 10, 1, true, false),
            RunVerdict::Worked,
        ];
        yield 'scanned and then out of time' => [
            new SavedSearchMembershipSweepReportModel(2, 10, 1, false, true),
            RunVerdict::Worked,
        ];
        yield 'searches caught up without entries' => [
            new SavedSearchMembershipSweepReportModel(2, 0, 0, true, false),
            RunVerdict::Worked,
        ];
        yield 'no searches and caught up' => [
            new SavedSearchMembershipSweepReportModel(0, 0, 0, true, false),
            RunVerdict::NothingDue,
        ];
        yield 'stopped for time before any entry' => [
            new SavedSearchMembershipSweepReportModel(2, 0, 0, false, true),
            RunVerdict::OutOfTime,
        ];
        yield 'a failed first chunk' => [
            new SavedSearchMembershipSweepReportModel(2, 0, 0, false, false),
            RunVerdict::Failed,
        ];
    }

    #[DataProvider('reports')]
    public function testTheRunVerdict(SavedSearchMembershipSweepReportModel $report, RunVerdict $expected): void
    {
        self::assertSame($expected, $report->runVerdict());
    }
}
