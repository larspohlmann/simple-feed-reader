<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

enum ListCacheWriteEffect
{
    case None;
    case ReadState;
    case RecordedByService;
    case ReaderWide;
    case Refresh;
}
