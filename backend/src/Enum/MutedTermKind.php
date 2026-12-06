<?php

declare(strict_types=1);

namespace App\Enum;

enum MutedTermKind: string
{
    case Words = 'words';
    case Account = 'account';
    case Title = 'title';
    case Category = 'category';
}
