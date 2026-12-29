<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * HTTP 429, or a 503 with a Retry-After: the feed is fine, so the answer is a schedule, not a diagnosis. It is not a
 * FeedUnreachableException: treated as one, it costs a healthy feed the erroring status and an hours-long backoff.
 */
final class FeedThrottledException extends FetchException
{
    public const int STATUS_CODE = Response::HTTP_TOO_MANY_REQUESTS;

    public function __construct(
        string $message,
        /** How long the site asked us to wait, when it said so at all. */
        public readonly ?int $retryAfterSeconds = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
