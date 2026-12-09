<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

final readonly class ListCacheTickReportModel
{
    public function __construct(public ListPagesRebuildReportModel $rebuild, public int $prunedChanges)
    {
    }
}
