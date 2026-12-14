<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Image\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Outbound\Image\Model\ImageVerificationReportModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageVerificationReportModelTest extends TestCase
{
    /** @return iterable<string, array{ImageVerificationReportModel, RunVerdict}> */
    public static function reports(): iterable
    {
        yield 'a measured image' => [new ImageVerificationReportModel(1, 0, 0, 0, 0), RunVerdict::Worked];
        yield 'a kept image' => [new ImageVerificationReportModel(0, 1, 0, 0, 0), RunVerdict::Worked];
        yield 'a dropped image' => [new ImageVerificationReportModel(0, 0, 1, 0, 0), RunVerdict::Worked];
        yield 'a retried image' => [new ImageVerificationReportModel(0, 0, 0, 1, 0), RunVerdict::Worked];
        yield 'an empty queue' => [ImageVerificationReportModel::none(), RunVerdict::NothingDue];
        yield 'images left for time and none processed' => [
            new ImageVerificationReportModel(0, 0, 0, 0, 4),
            RunVerdict::OutOfTime,
        ];
        yield 'some processed before time ran out' => [
            new ImageVerificationReportModel(2, 0, 0, 0, 4),
            RunVerdict::Worked,
        ];
    }

    #[DataProvider('reports')]
    public function testTheRunVerdict(ImageVerificationReportModel $report, RunVerdict $expected): void
    {
        self::assertSame($expected, $report->runVerdict());
    }
}
