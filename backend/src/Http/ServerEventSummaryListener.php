<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Curation\Summary\SummaryTextListener\SummaryTextListenerInterface;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\ServerEvent;

/** Sends each growth of the summary as a `delta` event carrying the whole text so far. */
final readonly class ServerEventSummaryListener implements SummaryTextListenerInterface
{
    public function __construct(private EventStreamResponse $response)
    {
    }

    public function textGrew(string $textSoFar): void
    {
        $this->response->sendEvent(new ServerEvent(
            json_encode(['text' => $textSoFar], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE),
            SummaryEventStream::DELTA,
        ));
    }
}
