<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Model;

enum MediaType: string
{
    case Image = 'image';
    case Video = 'video';
}
