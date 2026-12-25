<?php

declare(strict_types=1);

namespace App\Http\SweepReportJson;

use App\Service\Library\EpubExport\Model\EpubExportSweepReportModel;

final readonly class EpubExportSweepJson implements SweepReportJsonInterface
{
    /** @return array{steps: int, finished: int}|null */
    public function figures(object $report): ?array
    {
        if (!$report instanceof EpubExportSweepReportModel) {
            return null;
        }

        return ['steps' => $report->steps, 'finished' => $report->finished];
    }
}
