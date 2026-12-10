<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

enum ListCacheWriteEffect
{
    case Undeclared;
    case None;
    case ReadState;
    case RecordedByService;
    case ReaderWide;
    case Refresh;

    public function isRecordedForTheCaller(): bool
    {
        return match ($this) {
            self::ReadState, self::RecordedByService, self::ReaderWide => true,
            self::Undeclared, self::None, self::Refresh => false,
        };
    }
}
