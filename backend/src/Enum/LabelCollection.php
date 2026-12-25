<?php

declare(strict_types=1);

namespace App\Enum;

enum LabelCollection: string
{
    case Favorites = 'favorites';
    case Kept = 'kept';
    case Labeled = 'labeled';
}
