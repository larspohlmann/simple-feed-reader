<?php

declare(strict_types=1);

namespace App\Service\Content\Reader\BodyCleaning\BodyCleaningStep;

use App\Service\Content\Reader\BodyCleaning\Pass\BodyCleaningPass;
use App\Service\Foundation\Html\ImageVersions;
use App\Service\Foundation\Html\Support\Srcset;

final readonly class ImageVersionUrlResolver implements BodyCleaningStepInterface
{
    public function __construct(private ImageVersions $imageVersions)
    {
    }

    public function cleanIn(BodyCleaningPass $pass): void
    {
        foreach ($pass->document->querySelectorAll('img[data-srcset]') as $image) {
            $this->imageVersions->writeInto($image, $this->imageVersions->resolveAgainst(
                Srcset::candidates($image->getAttribute('data-srcset')),
                $pass->input->pageUrl,
            ));
        }
    }
}
