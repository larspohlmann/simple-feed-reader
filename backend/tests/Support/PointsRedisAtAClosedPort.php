<?php

declare(strict_types=1);

namespace App\Tests\Support;

/** Boots the next kernel against a Redis that refuses every connection; call before createClient(). */
trait PointsRedisAtAClosedPort
{
    private ?string $previousRedisUrl = null;

    private function pointRedisAtAClosedPort(): void
    {
        $previous = $_SERVER['REDIS_URL'] ?? '';
        $this->previousRedisUrl = \is_string($previous) ? $previous : '';
        $this->writeRedisUrl('redis://127.0.0.1:1');
    }

    private function restoreRedisUrl(): void
    {
        if ($this->previousRedisUrl === null) {
            return;
        }

        $this->writeRedisUrl($this->previousRedisUrl);
        $this->previousRedisUrl = null;
    }

    private function writeRedisUrl(string $url): void
    {
        $_SERVER['REDIS_URL'] = $url;
        $_ENV['REDIS_URL'] = $url;
        putenv('REDIS_URL=' . $url);
    }
}
