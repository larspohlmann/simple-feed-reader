<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Exception;

final class UnreadableEpubChapterException extends \RuntimeException
{
    public function __construct(int $entryId)
    {
        parent::__construct(\sprintf('The chapter just stored for entry %d cannot be read back.', $entryId));
    }
}
