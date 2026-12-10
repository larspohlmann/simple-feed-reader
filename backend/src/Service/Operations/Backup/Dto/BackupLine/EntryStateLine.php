<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\EntryState;
use App\Entity\Label;
use App\Service\Operations\Backup\Dto\RestoreGate\RestoreGateInterface;

/**
 * The account's per-entry state: read/favourite/kept/viewed flags, their
 * timestamps and the account's label names on the entry, matched to a
 * restored entry by (feed, guidHash) — never by guid, since hashing it
 * outside the Entry constructor is forbidden.
 */
final readonly class EntryStateLine implements BackupLineInterface, RestoreGateInterface
{
    public function __construct(
        public string $feedUrl,
        public string $guidHash,
        public bool $isHidden,
        public bool $isFavorite,
        public bool $isKept,
        public ?\DateTimeImmutable $hiddenAt,
        public bool $isViewed,
        public ?\DateTimeImmutable $viewedAt,
        public ?\DateTimeImmutable $likedAt,
        /** @var list<string> */
        public array $labels = [],
    ) {
    }

    /** @param list<string> $labels the names of the account's labels on the state's entry */
    public static function fromState(EntryState $state, string $feedUrl, array $labels): self
    {
        return new self(
            feedUrl: $feedUrl,
            guidHash: $state->getEntry()->getGuidHash(),
            isHidden: $state->isHidden(),
            isFavorite: $state->isFavorite(),
            isKept: $state->isKept(),
            hiddenAt: $state->getHiddenAt(),
            isViewed: $state->isViewed(),
            viewedAt: $state->getViewedAt(),
            likedAt: $state->getLikedAt(),
            labels: $labels,
        );
    }

    #[\Override]
    #[\NoDiscard]
    public function requireRestorable(): static
    {
        $names = array_map(trim(...), $this->labels);

        return clone($this, ['labels' => array_values(array_filter(
            $names,
            static fn (string $name): bool => '' !== $name && mb_strlen($name) <= Label::NAME_MAX_LENGTH,
        ))]);
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @return array<string, mixed>
     */
    public static function resolveWire(array $decoded): array
    {
        if (null === ($decoded['labels'] ?? null)) {
            unset($decoded['labels']);
        }

        return $decoded;
    }
}
