<?php

declare(strict_types=1);

namespace App\Http\SweepReportJson;

use App\Service\Operations\Maintenance\Model\ListPagesSweepReportModel;

final readonly class ListPagesSweepJson implements SweepReportJsonInterface
{
    /** @return array{rebuiltUsers: int, deferredUsers: int, prunedChanges: int}|null */
    public function figures(object $report): ?array
    {
        if (!$report instanceof ListPagesSweepReportModel) {
            return null;
        }

        return [
            'rebuiltUsers' => $report->rebuiltUsers,
            'deferredUsers' => $report->deferredUsers,
            'prunedChanges' => $report->prunedChanges,
        ];
    }
}
