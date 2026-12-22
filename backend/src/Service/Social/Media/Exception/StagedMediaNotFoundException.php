<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Exception;

final class StagedMediaNotFoundException extends \RuntimeException
{
    public static function fromUnreadableVideo(?\Throwable $previous = null): self
    {
        return new self('The staged video can no longer be read. Add it again.', previous: $previous);
    }
}
