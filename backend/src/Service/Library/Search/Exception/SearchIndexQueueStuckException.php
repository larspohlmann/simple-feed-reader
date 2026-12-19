<?php

declare(strict_types=1);

namespace App\Service\Library\Search\Exception;

/** The engine's task queue was still busy when the wait for it ran out; a retry would only wait again. */
final class SearchIndexQueueStuckException extends SearchEngineUnavailableException
{
}
