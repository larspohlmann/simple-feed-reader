<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Exception;

final class MediaStillProcessingException extends \RuntimeException
{
    public const int POLL_SECONDS = 30;
}
