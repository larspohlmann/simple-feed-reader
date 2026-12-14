<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh\Model;

use App\Service\Ingestion\Refresh\Model\HousekeepingWorkModel;
use PHPUnit\Framework\TestCase;

final class HousekeepingWorkModelTest extends TestCase
{
    public function testTheTotalSumsEveryStep(): void
    {
        self::assertSame(7, new HousekeepingWorkModel(1, 2, 4)->total());
    }

    public function testWithReclaimedKeepsTheOtherSteps(): void
    {
        $work = new HousekeepingWorkModel(0, 2, 4)->withReclaimed(1);

        self::assertSame([1, 2, 4], [$work->reclaimed, $work->recorded, $work->pruned]);
    }
}
