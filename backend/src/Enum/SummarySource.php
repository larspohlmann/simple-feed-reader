<?php

declare(strict_types=1);

namespace App\Enum;

enum SummarySource: string
{
    case Reader = 'reader';
    case Original = 'original';
    case Transcript = 'transcript';
}
