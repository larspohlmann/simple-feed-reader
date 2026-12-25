<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Outbound\Mail\Digest\DigestSource\DigestSourceInterface;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;

/** A DigestSourceInterface with the same sections for every reader and window. */
final readonly class FixedDigestSource implements DigestSourceInterface
{
    /** @param list<DigestSectionModel> $sections */
    public function __construct(private array $sections, private ?string $overviewPath = null)
    {
    }

    public function findSections(int $userId, \DateTimeImmutable $since): array
    {
        return $this->sections;
    }

    public function overviewPath(): ?string
    {
        return $this->overviewPath;
    }
}
