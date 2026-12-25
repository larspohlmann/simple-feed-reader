<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Exception;

final class EpubExportNotFailedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Only a failed export can be retried.');
    }
}
