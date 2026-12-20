<?php

declare(strict_types=1);

namespace App\Tests\Http\SweepReportJson;

use App\Http\SweepReportJson\RunVerdictJson;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use PHPUnit\Framework\TestCase;

final class RunVerdictJsonTest extends TestCase
{
    public function testEachVerdictReadsAsItsOwnFigures(): void
    {
        self::assertSame(
            [
                ['worked' => true, 'failed' => false],
                ['worked' => false, 'failed' => false],
                ['worked' => false, 'failed' => false],
                ['worked' => false, 'failed' => true],
            ],
            array_map(new RunVerdictJson()->figures(...), RunVerdict::cases()),
        );
    }

    public function testAnotherSweepsReportIsLeftToItsOwnMapper(): void
    {
        self::assertNull(new RunVerdictJson()->figures(new \stdClass()));
    }
}
