<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

final readonly class EntryIdRangeModel
{
    public function __construct(public int $oldestEntryId, public int $newestEntryId)
    {
    }
}
