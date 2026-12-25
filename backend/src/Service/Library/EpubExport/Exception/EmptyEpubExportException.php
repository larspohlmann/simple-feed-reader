<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Exception;

final class EmptyEpubExportException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('No article fits this export.');
    }
}
