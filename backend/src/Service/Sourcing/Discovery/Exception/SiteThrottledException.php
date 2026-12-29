<?php

declare(strict_types=1);

namespace App\Service\Sourcing\Discovery\Exception;

/**
 * The site asked us to wait (a 429, or a 503 naming a wait): the caller must not ask it again now, and must not read
 * that as "no feed here".
 */
final class SiteThrottledException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('The site asked us to slow down.', previous: $previous);
    }
}
