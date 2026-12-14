<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class ListCacheTickReportModel implements VerdictReportInterface
{
    public function __construct(public ListPagesRebuildReportModel $rebuild, public int $prunedChanges)
    {
    }

    public function runVerdict(): RunVerdict
    {
        return RunVerdict::fromWorkDoneAndLeftForTime($this->rebuild->rebuiltUsers, $this->rebuild->deferredUsers);
    }
}
