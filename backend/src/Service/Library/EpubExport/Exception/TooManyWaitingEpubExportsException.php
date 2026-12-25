<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Exception;

final class TooManyWaitingEpubExportsException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Too many exports are waiting already.');
    }
}
