<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Label;
use App\Repository\EffectiveReadState;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Service\Operations\Backup\Dto\RestoreGate\RestoreGateInterface;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Model\BackedUpFeedModel;

/**
 * The account's per-entry state: read/viewed flags, their dates, the marks and the account's labels
 * on the entry, matched to a restored entry by (feed, guidHash) — never by guid, since hashing
 * it outside the Entry constructor is forbidden. A file from before the marks object holds them flat,
 * with isFavorite/isKept flags, and one from before label dates lists bare label names; reading nests both.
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
        /** @var list<BackedUpLabel> */
        public array $datedLabels = [],
    ) {
    }

    /** @param list<NamedLabelModel> $datedLabels the account's labels on the state's entry */
    public static function fromState(EntryState $state, string $feedUrl, array $datedLabels): self
    {
        return new self(
            feedUrl: $feedUrl,
            guidHash: $state->getEntry()->getGuidHash(),
            isHidden: $state->isHidden(),
            hiddenAt: $state->getHiddenAt(),
            isViewed: $state->isViewed(),
            viewedAt: $state->getViewedAt(),
            marks: BackedUpMarks::fromMarks($state->marks()),
            datedLabels: self::buildBackedUpLabels($datedLabels),
        );
    }

    /**
     * For a labelled entry without a state: the line, and the state a restore makes of it, reads as the feed's
     * mark-all-read has the entry.
     *
     * @param list<NamedLabelModel> $datedLabels the account's labels on the entry
     */
    public static function fromLabels(array $datedLabels, Entry $entry, BackedUpFeedModel $feed): self
    {
        $isHidden = EffectiveReadState::isHidden(null, $feed->markedReadUntil, $entry->getEffectiveDate());

        return new self(
            feedUrl: $feed->url,
            guidHash: $entry->getGuidHash(),
            isHidden: $isHidden,
            hiddenAt: $isHidden ? $feed->markedReadUntil : null,
            isViewed: false,
            viewedAt: null,
            marks: new BackedUpMarks(),
            datedLabels: self::buildBackedUpLabels($datedLabels),
        );
    }

    /**
     * @param list<NamedLabelModel> $datedLabels
     *
     * @return list<BackedUpLabel>
     */
    private static function buildBackedUpLabels(array $datedLabels): array
    {
        return array_map(
            static fn (NamedLabelModel $label): BackedUpLabel => new BackedUpLabel($label->name, $label->labeledAt),
            $datedLabels,
        );
    }

    /** @return list<NamedLabelModel> a label without a date takes the later mark date, or else the article's own */
    public function toNamedLabels(\DateTimeImmutable $effectiveDate): array
    {
        $fallbackDate = $this->marks->toEntryMarks($effectiveDate)->findLastSavedAt() ?? $effectiveDate;

        return array_map(
            static fn (BackedUpLabel $label): NamedLabelModel => new NamedLabelModel(
                $label->name,
                $label->labeledAt ?? $fallbackDate,
            ),
            $this->datedLabels,
        );
    }

    #[\Override]
    #[\NoDiscard]
    public function requireRestorable(): static
    {
        $trimmed = array_map(
            static fn (BackedUpLabel $label): BackedUpLabel => new BackedUpLabel(trim($label->name), $label->labeledAt),
            $this->datedLabels,
        );

        return clone($this, ['datedLabels' => array_values(array_filter(
            $trimmed,
            static fn (BackedUpLabel $label): bool => '' !== $label->name
                && mb_strlen($label->name) <= Label::NAME_MAX_LENGTH,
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
        return self::nestLegacyLabels(self::nestLegacyMarks($decoded));
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @return array<string, mixed>
     *
     * @throws InvalidBackupException
     */
    private static function nestLegacyLabels(array $decoded): array
    {
        $decoded['datedLabels'] ??= self::buildUndatedLabels($decoded['labels'] ?? []);
        unset($decoded['labels']);

        return $decoded;
    }

    /**
     * @return list<array{name: string, labeledAt: null}>
     *
     * @throws InvalidBackupException
     */
    private static function buildUndatedLabels(mixed $names): array
    {
        if (!\is_array($names)) {
            throw new InvalidBackupException('Field "labels" is missing or not an array.');
        }

        $undatedLabels = [];
        foreach ($names as $index => $name) {
            if (!\is_string($name)) {
                throw new InvalidBackupException(\sprintf('Field "labels[%s]" is missing or not a string.', $index));
            }
            $undatedLabels[] = ['name' => $name, 'labeledAt' => null];
        }

        return $undatedLabels;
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
