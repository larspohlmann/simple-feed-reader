<?php

declare(strict_types=1);

namespace App\Http\SweepReportJson;

use App\Service\Library\Rule\Model\RuleBackfillReportModel;

final readonly class RuleBackfillJson implements SweepReportJsonInterface
{
    /** @return array{rulesSwept: int, candidatesScanned: int, resultsStored: int, caughtUp: bool}|null */
    public function figures(object $report): ?array
    {
        if (!$report instanceof RuleBackfillReportModel) {
            return null;
        }

        return [
            'rulesSwept' => $report->rulesSwept,
            'candidatesScanned' => $report->candidatesScanned,
            'resultsStored' => $report->resultsStored,
            'caughtUp' => $report->caughtUp,
        ];
    }
}
