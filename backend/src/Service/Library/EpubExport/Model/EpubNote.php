<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Model;

enum EpubNote: string
{
    case Unreadable = 'unreadable';
    case Preview = 'preview';
}
