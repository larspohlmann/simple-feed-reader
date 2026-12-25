<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport\FeatureUse;

use App\Enum\EpubExportStatus;
use App\Enum\PlannedTask;
use App\Repository\EpubExportRepository;
use App\Service\Library\EpubExport\FeatureUse\EpubExportsInUse;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsEpubExports;

final class EpubExportsInUseTest extends DbTestCase
{
    use SeedsEpubExports;

    public function testNamesTheEpubExportsTask(): void
    {
        self::assertSame([PlannedTask::EpubExports], $this->check()->plannedTasks());
    }

    public function testExportsAreNotInUseWithoutOne(): void
    {
        self::assertFalse($this->check()->isInUse());
    }

    public function testAFinishedExportKeepsExportsInUse(): void
    {
        $this->seedEpubExport('2026-12-25 09:00:00', EpubExportStatus::Ready);

        self::assertTrue($this->check()->isInUse());
    }

    private function check(): EpubExportsInUse
    {
        $exports = self::getContainer()->get(EpubExportRepository::class);
        self::assertInstanceOf(EpubExportRepository::class, $exports);

        return new EpubExportsInUse($exports);
    }
}
