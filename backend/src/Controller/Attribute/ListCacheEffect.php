<?php

declare(strict_types=1);

namespace App\Controller\Attribute;

use App\Service\Library\ListCache\Model\ListCacheWriteEffect;

#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class ListCacheEffect
{
    public function __construct(public ListCacheWriteEffect $effect)
    {
    }
}
