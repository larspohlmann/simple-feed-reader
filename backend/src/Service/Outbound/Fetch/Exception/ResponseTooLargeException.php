<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Exception;

use App\Service\Outbound\Fetch\Model\ResponseSizeLimit;

final class ResponseTooLargeException extends FetchException
{
    /** @throws self when $observedBytes exceeds the limit */
    public static function throwIfExceeded(ResponseSizeLimit $limit, int $observedBytes, ?string $url = null): void
    {
        self::throwIfOver($limit->bytes(), $limit->label(), $observedBytes, $url);
    }

    /** @throws self when $observedBytes exceeds $maxBytes */
    public static function throwIfBytesExceeded(int $maxBytes, int $observedBytes): void
    {
        self::throwIfOver($maxBytes, $maxBytes . ' bytes', $observedBytes, null);
    }

    private static function throwIfOver(int $maxBytes, string $limitLabel, int $observedBytes, ?string $url): void
    {
        if ($observedBytes <= $maxBytes) {
            return;
        }

        $reason = sprintf('the response is larger than the %s limit', $limitLabel);

        throw new self(null === $url ? $reason : sprintf('%s: %s', $url, $reason));
    }
}
