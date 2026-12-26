<?php

declare(strict_types=1);

namespace App\Enum;

enum DigestImageDelivery: string
{
    case Embedded = 'embedded';
    case Linked = 'linked';
}
