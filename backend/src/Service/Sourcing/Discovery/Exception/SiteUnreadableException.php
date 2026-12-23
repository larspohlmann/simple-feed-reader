<?php

declare(strict_types=1);

namespace App\Service\Sourcing\Discovery\Exception;

/** The site did not answer, refused us or answered too much: whether the address serves a feed stays unknown. */
final class SiteUnreadableException extends \RuntimeException
{
}
