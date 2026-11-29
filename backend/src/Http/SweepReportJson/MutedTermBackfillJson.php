<?php

declare(strict_types=1);

namespace App\Http\SweepReportJson;

use App\Service\Library\Mute\Model\MutedTermBackfillReportModel;

final readonly class MutedTermBackfillJson implements SweepReportJsonInterface
{
    /** @return array{termsSwept: int, candidatesScanned: int, entriesMuted: int, caughtUp: bool}|null */
    public function figures(object $report): ?array
    {
        if (!$report instanceof MutedTermBackfillReportModel) {
            return null;
        }

        return [
            'termsSwept' => $report->termsSwept,
            'candidatesScanned' => $report->candidatesScanned,
            'entriesMuted' => $report->entriesMuted,
            'caughtUp' => $report->caughtUp,
        ];
    }
}
