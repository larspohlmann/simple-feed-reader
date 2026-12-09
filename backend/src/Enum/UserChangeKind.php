<?php

declare(strict_types=1);

namespace App\Enum;

enum UserChangeKind: string
{
    case EntryState = 'entry_state';
    case Unclassified = 'unclassified';
}
