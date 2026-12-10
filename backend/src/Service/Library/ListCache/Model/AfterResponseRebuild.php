<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

enum AfterResponseRebuild
{
    case AllViews;
    case StaleViews;
}
