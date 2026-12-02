<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Content\Reader\BodyCleaning\Model\BodyCleaningInputModel;
use App\Service\Content\Reader\BodyCleaning\Pass\BodyCleaningPass;
use Dom\HTMLDocument;

final class BodyCleaningPasses
{
    public static function over(HTMLDocument $document, ?BodyCleaningInputModel $input = null): BodyCleaningPass
    {
        return new BodyCleaningPass($document, $input ?? BodyCleaningInputs::nothingKnown());
    }
}
