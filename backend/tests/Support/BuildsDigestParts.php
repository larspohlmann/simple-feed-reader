<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPartModel;

trait BuildsDigestParts
{
    private static function buildPart(DigestGroupModel $first, DigestGroupModel ...$others): DigestPartModel
    {
        return new DigestPartModel('digest.part_saved_searches', [$first, ...array_values($others)]);
    }
}
