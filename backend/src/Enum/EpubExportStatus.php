<?php

declare(strict_types=1);

namespace App\Enum;

enum EpubExportStatus: string
{
    case Queued = 'queued';
    case Preparing = 'preparing';
    case Ready = 'ready';
    case Failed = 'failed';

    /** @return list<self> */
    public static function unfinished(): array
    {
        return [self::Queued, self::Preparing];
    }
}
