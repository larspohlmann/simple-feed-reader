<?php

declare(strict_types=1);

namespace App\Http\SweepReportJson;

use App\Service\Library\Rule\Model\RuleBackfillReportModel;

final readonly class MutedTermBackfillJson implements SweepReportJsonInterface
{
    /** @return array{termsSwept: int, candidatesScanned: int, entriesMuted: int, caughtUp: bool}|null */
    public function figures(object $report): ?array
    {
        if (!$report instanceof RuleBackfillReportModel) {
            return null;
        }

        return [
            'termsSwept' => $report->rulesSwept,
            'candidatesScanned' => $report->candidatesScanned,
            'entriesMuted' => $report->resultsStored,
            'caughtUp' => $report->caughtUp,
        ];
    }
}
