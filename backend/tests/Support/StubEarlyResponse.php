<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Foundation\Process\EarlyResponse\EarlyResponseInterface;

/** Sends every response early, as PHP-FPM does, until a test says the host cannot. */
final class StubEarlyResponse implements EarlyResponseInterface
{
    public bool $allowsWorkAfterResponse = true;

    public function allowsWorkAfterResponse(): bool
    {
        return $this->allowsWorkAfterResponse;
    }
}
