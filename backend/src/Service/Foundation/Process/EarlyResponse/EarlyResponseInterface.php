<?php

declare(strict_types=1);

namespace App\Service\Foundation\Process\EarlyResponse;

interface EarlyResponseInterface
{
    /** Whether the response can reach the client before kernel.terminate work runs. */
    public function allowsWorkAfterResponse(): bool;
}
