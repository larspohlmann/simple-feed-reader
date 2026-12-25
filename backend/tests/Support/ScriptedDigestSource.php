<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Outbound\Mail\Digest\DigestSource\DigestSourceInterface;

/** A DigestSourceInterface without sections that runs the script for each reader, which may throw. */
final readonly class ScriptedDigestSource implements DigestSourceInterface
{
    /** @param \Closure(int): void $script */
    public function __construct(private \Closure $script)
    {
    }

    public function findSections(int $userId, \DateTimeImmutable $since): array
    {
        ($this->script)($userId);

        return [];
    }
}
