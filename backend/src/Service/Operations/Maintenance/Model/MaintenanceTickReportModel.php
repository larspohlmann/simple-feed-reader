<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Ingestion\Refresh\Model\RefreshReportModel;
use App\Service\Operations\Logging\Loki\Model\LokiSpoolReportModel;

final readonly class MaintenanceTickReportModel implements VerdictReportInterface
{
    public function __construct(
        public RefreshReportModel $refresh,
        public MaintenanceSweepsModel $sweeps,
        public LokiSpoolReportModel $logShipping,
    ) {
    }

    public function runVerdict(): RunVerdict
    {
        return RunVerdict::Worked;
    }
}
