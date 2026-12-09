<?php

declare(strict_types=1);

namespace App\Service\Foundation\Process\EarlyResponse;

/** Asked per call: the container compiles in the CLI, which never has the function. */
final readonly class FastCgiEarlyResponse implements EarlyResponseInterface
{
    public function allowsWorkAfterResponse(): bool
    {
        return \function_exists('fastcgi_finish_request');
    }
}
