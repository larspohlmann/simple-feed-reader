<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\EntryState;
use App\Entity\Label;
use App\Service\Operations\Backup\Dto\RestoreGate\RestoreGateInterface;
use App\Service\Operations\Backup\Exception\InvalidBackupException;

/**
 * The account's per-entry state: read/viewed flags, their dates, the marks and the account's label
 * names on the entry, matched to a restored entry by (feed, guidHash) — never by guid, since hashing
 * it outside the Entry constructor is forbidden. A file from before the marks object holds them flat,
 * with isFavorite/isKept flags; reading one nests them.
 */
final readonly class EntryStateLine implements BackupLineInterface, RestoreGateInterface
{
    public function __construct(
        public string $feedUrl,
        public string $guidHash,
        public bool $isHidden,
        public ?\DateTimeImmutable $hiddenAt,
        public bool $isViewed,
        public ?\DateTimeImmutable $viewedAt,
        public BackedUpMarks $marks,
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
            hiddenAt: $state->getHiddenAt(),
            isViewed: $state->isViewed(),
            viewedAt: $state->getViewedAt(),
            marks: BackedUpMarks::fromMarks($state->marks()),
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
     *
     * @throws InvalidBackupException
     */
    public static function resolveWire(array $decoded): array
    {
        $decoded = self::nestLegacyMarks($decoded);
        if (null === ($decoded['labels'] ?? null)) {
            unset($decoded['labels']);
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @return array<string, mixed>
     *
     * @throws InvalidBackupException
     */
    private static function nestLegacyMarks(array $decoded): array
    {
        $marks = \is_array($decoded['marks'] ?? null) ? $decoded['marks'] : [];
        foreach (['favoritedAt', 'keptAt', 'likedAt'] as $date) {
            if (\array_key_exists($date, $decoded)) {
                $marks[$date] ??= $decoded[$date];
                unset($decoded[$date]);
            }
        }
        foreach (['isFavorite' => 'legacyFavorite', 'isKept' => 'legacyKept'] as $flag => $legacy) {
            if (isset($decoded[$flag]) && !\is_bool($decoded[$flag])) {
                throw new InvalidBackupException(\sprintf('Field "%s" is not a boolean.', $flag));
            }
            $marks[$legacy] ??= $decoded[$flag] ?? false;
            unset($decoded[$flag]);
        }
        $decoded['marks'] = $marks;

        return $decoded;
    }
}
