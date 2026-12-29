<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Feed\Model;

/** How long a publisher asks us to stay away: its answer's freshness, and its document's `<ttl>`. */
final readonly class PublisherWaitModel
{
    private const int MAXIMUM_MINUTES = 1440;
    private const int MAXIMUM_SECONDS = self::MAXIMUM_MINUTES * 60;

    public int $freshForSeconds;
    public int $ttlMinutes;

    public function __construct(int $freshForSeconds = 0, int $ttlMinutes = 0)
    {
        $this->freshForSeconds = min(self::MAXIMUM_SECONDS, $freshForSeconds);
        $this->ttlMinutes = min(self::MAXIMUM_MINUTES, $ttlMinutes);
    }

    public static function none(): self
    {
        return new self();
    }
}
