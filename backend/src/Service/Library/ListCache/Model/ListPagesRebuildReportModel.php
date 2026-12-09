<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

final readonly class ListPagesRebuildReportModel
{
    public function __construct(public int $rebuiltUsers, public int $deferredUsers)
    {
    }
}
