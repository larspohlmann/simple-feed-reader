<?php

declare(strict_types=1);

namespace App\Http\SweepReportJson;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;

final readonly class RunVerdictJson implements SweepReportJsonInterface
{
    /** @return array{worked: bool, failed: bool}|null */
    public function figures(object $report): ?array
    {
        if (!$report instanceof RunVerdict) {
            return null;
        }

        return [
            'worked' => $report === RunVerdict::Worked,
            'failed' => $report === RunVerdict::Failed,
        ];
    }
}
