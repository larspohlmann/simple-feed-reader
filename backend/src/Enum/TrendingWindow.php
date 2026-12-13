<?php

declare(strict_types=1);

namespace App\Enum;

use App\Exception\ValidationException;

enum TrendingWindow: string
{
    use RequestValueParsing;

    case Day = 'day';
    case Week = 'week';

    public const int STORIES_WORTH_SHOWING = 5;
    public const int MULTIPLE_SOURCES = 2;
    public const int RISING_SOURCES = 3;
    public const int RISING_SECONDS = 2 * self::HOUR;

    private const int HOUR = 3_600;
    private const int PER_MILLE = 1_000;

    /** @throws ValidationException when the value names neither window */
    public static function fromRequestValue(?string $value): self
    {
        if ($value === null || $value === '') {
            return self::Day;
        }

        return self::caseOrRefusal($value, 'window');
    }

    public function startBefore(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(\sprintf('-%d seconds', $this->spanSeconds()));
    }

    public static function risingSince(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(\sprintf('-%d seconds', self::RISING_SECONDS));
    }

    private function spanSeconds(): int
    {
        return match ($this) {
            self::Day => 24 * self::HOUR,
            self::Week => 7 * 24 * self::HOUR,
        };
    }

    /** A story the reader is shown in the returned window is left out of this one unless it adds older members (D41). */
    public function shorterWindow(): ?self
    {
        return match ($this) {
            self::Day => null,
            self::Week => self::Day,
        };
    }

    public function rebuildIntervalSeconds(): int
    {
        return match ($this) {
            self::Day => self::HOUR,
            self::Week => 3 * self::HOUR,
        };
    }

    /** How often the window takes in arrivals between full builds; null for a window only its builds change. */
    public function tickIntervalSeconds(): ?int
    {
        return match ($this) {
            self::Day => 5 * 60,
            self::Week => null,
        };
    }

    /** What a tick of the window is assumed to take before one was measured. */
    public function firstTickEstimateMilliseconds(): int
    {
        return 2_000;
    }

    /** What a tick assumes a build of a window never built takes: a week build measured about 25 s on Strato. */
    public function firstBuildEstimateMilliseconds(): int
    {
        return match ($this) {
            self::Day => 5_000,
            self::Week => 30_000,
        };
    }

    /** Two entries further apart than this never link, however alike their headlines. */
    public function maxLinkGapSeconds(): int
    {
        return match ($this) {
            self::Day => 36 * self::HOUR,
            self::Week => 48 * self::HOUR,
        };
    }

    public function minSubscribedFeeds(): int
    {
        return match ($this) {
            self::Day => 3,
            self::Week => 5,
        };
    }

    /** The preferred minimum: the floor, or this window's share of the reader's active feeds when that is more. */
    public function computeMinimumOutlets(int $activeFeeds): int
    {
        $shareRoundedUp = intdiv($this->activeSharePerMille() * $activeFeeds + self::PER_MILLE - 1, self::PER_MILLE);

        return max($this->minSubscribedFeeds(), $shareRoundedUp);
    }

    private function activeSharePerMille(): int
    {
        return match ($this) {
            self::Day => 30,
            self::Week => 25,
        };
    }
}
