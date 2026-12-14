<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class ListPagesSweepReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $rebuiltUsers,
        public int $deferredUsers,
        public int $prunedChanges,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0);
    }

    public function runVerdict(): RunVerdict
    {
        return RunVerdict::fromWorkDoneAndLeftForTime($this->rebuiltUsers, $this->deferredUsers);
    }
}
