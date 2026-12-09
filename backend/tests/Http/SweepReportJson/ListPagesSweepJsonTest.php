<?php

declare(strict_types=1);

namespace App\Tests\Http\SweepReportJson;

use App\Http\SweepReportJson\ListPagesSweepJson;
use App\Service\Operations\Maintenance\Model\ListPagesSweepReportModel;
use PHPUnit\Framework\TestCase;

final class ListPagesSweepJsonTest extends TestCase
{
    public function testTheReportReadsAsItsFigures(): void
    {
        self::assertSame(
            ['rebuiltUsers' => 3, 'deferredUsers' => 2, 'prunedChanges' => 1],
            new ListPagesSweepJson()->figures(new ListPagesSweepReportModel(3, 2, 1)),
        );
    }

    public function testAnotherSweepsReportIsLeftToItsOwnMapper(): void
    {
        self::assertNull(new ListPagesSweepJson()->figures(new \stdClass()));
    }
}
