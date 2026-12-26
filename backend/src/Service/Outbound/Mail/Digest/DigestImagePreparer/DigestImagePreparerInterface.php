<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\DigestImagePreparer;

use App\Entity\DigestSettings;
use App\Service\Outbound\Mail\Digest\Model\DigestImageSetModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;

interface DigestImagePreparerInterface
{
    public function prepareImages(DigestModel $model, DigestSettings $settings): DigestImageSetModel;
}
