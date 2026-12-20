<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\EntryState;
use App\Entity\Label;
use App\Service\Operations\Backup\Dto\RestoreGate\RestoreGateInterface;
use App\Service\Operations\Backup\Exception\InvalidBackupException;

/**
 * The account's per-entry state: read/viewed flags, the favourite/kept/liked/hidden/viewed
 * dates and the account's label names on the entry, matched to a restored entry by
 * (feed, guidHash) — never by guid, since hashing it outside the Entry constructor is
 * forbidden. A file from before the dates holds isFavorite/isKept flags; reading one turns
 * each true into the undated mark, which a restore dates with the entry's own date.
 */
final readonly class EntryStateLine implements BackupLineInterface, RestoreGateInterface
{
    private const string UNDATED_MARK = '@0';

    public function __construct(
        public string $feedUrl,
        public string $guidHash,
        public bool $isHidden,
        public ?\DateTimeImmutable $hiddenAt,
        public bool $isViewed,
        public ?\DateTimeImmutable $viewedAt,
        public ?\DateTimeImmutable $likedAt,
        /** @var list<string> */
        public array $labels = [],
        public ?\DateTimeImmutable $favoritedAt = null,
        public ?\DateTimeImmutable $keptAt = null,
    ) {
    }

    /** @param list<string> $labels the names of the account's labels on the state's entry */
    public static function fromState(EntryState $state, string $feedUrl, array $labels): self
    {
        return new self(
            feedUrl: $feedUrl,
            guidHash: $state->getEntry()->getGuidHash(),
            isHidden: $state->isHidden(),
            hiddenAt: $state->getHiddenAt(),
            isViewed: $state->isViewed(),
            viewedAt: $state->getViewedAt(),
            likedAt: $state->getLikedAt(),
            labels: $labels,
            favoritedAt: $state->getFavoritedAt(),
            keptAt: $state->getKeptAt(),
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
     *
     * @throws InvalidBackupException
     */
    public static function resolveWire(array $decoded): array
    {
        foreach (['isFavorite' => 'favoritedAt', 'isKept' => 'keptAt'] as $flag => $date) {
            if (isset($decoded[$flag]) && !\is_bool($decoded[$flag])) {
                throw new InvalidBackupException(sprintf('Field "%s" is not a boolean.', $flag));
            }
            if (true === ($decoded[$flag] ?? null) && null === ($decoded[$date] ?? null)) {
                $decoded[$date] = self::UNDATED_MARK;
            }
            unset($decoded[$flag]);
        }
        if (null === ($decoded['labels'] ?? null)) {
            unset($decoded['labels']);
        }

        return $decoded;
    }

    #[\NoDiscard]
    public static function isUndatedMark(\DateTimeImmutable $markedAt): bool
    {
        return 0 === $markedAt->getTimestamp();
    }
}
