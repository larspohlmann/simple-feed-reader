<?php

declare(strict_types=1);

namespace App\Enum;

enum RuleConditionKind: string
{
    case Words = 'words';
    case Account = 'account';
    case Title = 'title';
    case Category = 'category';
}
