<?php

declare(strict_types=1);

namespace App\Service\Foundation\Process\EarlyResponse;

interface EarlyResponseInterface
{
    public function allowsWorkAfterResponse(): bool;
}
