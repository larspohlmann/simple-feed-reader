<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class AllowList
{
    /** @var list<array{origin: string, rule: string, reason: string, issue: string}> */
    private const ENTRIES = [
        [
            'origin' => 'SharedLinkRepository::sweepUnreferenced',
            'rule' => 'full-scan',
            'reason' => 'The background prune checks every still-referenced link (94 % have no unreferenced_since) '
                . 'against link_card and entry by design; the index lookup reads the same rows (dev: 44 ms).',
            'issue' => '#2755',
        ],
    ];

    /** @param list<array{origin: string, rule: string, reason: string, issue: string}> $entries */
    public function __construct(private array $entries = self::ENTRIES)
    {
    }

    public function isAllowed(string $origin, string $rule): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry['origin'] === $origin && $entry['rule'] === $rule) {
                return true;
            }
        }

        return false;
    }
}
