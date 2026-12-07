<?php

declare(strict_types=1);

namespace App\Service\Operations\SelfUpdate\Model;

enum UpdateRequestKind: string
{
    case Update = 'update';
    case Configure = 'configure';
}
