<?php

declare(strict_types=1);

namespace App\Service\Foundation\RunVerdict\VerdictReport;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;

interface VerdictReportInterface
{
    public function runVerdict(): RunVerdict;
}
