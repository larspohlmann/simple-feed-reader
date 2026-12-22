<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Exception;

/** A file being uploaded vanished or could not be read, so the request was never sent whole. */
final class UploadUnreadableException extends \RuntimeException
{
}
