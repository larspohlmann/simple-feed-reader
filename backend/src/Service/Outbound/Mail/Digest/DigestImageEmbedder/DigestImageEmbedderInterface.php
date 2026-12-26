<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\DigestImageEmbedder;

use App\Service\Outbound\Mail\Digest\Model\DigestImageSetModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;

interface DigestImageEmbedderInterface
{
    public function embed(DigestModel $model): DigestImageSetModel;
}
