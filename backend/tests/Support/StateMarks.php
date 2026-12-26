<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\EntryMarks;
use App\Entity\EntryState;

final class StateMarks
{
    private function __construct()
    {
    }

    public static function markFavorite(EntryState $state, ?\DateTimeImmutable $when = null): EntryState
    {
        return self::replaceMarks($state, $state->marks()->withFavoritedAt($when ?? new \DateTimeImmutable()));
    }

    public static function clearFavorite(EntryState $state): EntryState
    {
        return self::replaceMarks($state, $state->marks()->withoutFavorite());
    }

    public static function markKept(EntryState $state, ?\DateTimeImmutable $when = null): EntryState
    {
        return self::replaceMarks($state, $state->marks()->withKeptAt($when ?? new \DateTimeImmutable()));
    }

    public static function clearKept(EntryState $state): EntryState
    {
        return self::replaceMarks($state, $state->marks()->withoutKept());
    }

    public static function markLiked(EntryState $state, \DateTimeImmutable $likedAt): EntryState
    {
        return self::replaceMarks($state, $state->marks()->withLikedAt($likedAt));
    }

    public static function markRead(EntryState $state, ?\DateTimeImmutable $when = null): EntryState
    {
        $state->hide($when ?? new \DateTimeImmutable());

        return $state;
    }

    public static function markViewed(EntryState $state, ?\DateTimeImmutable $when = null): EntryState
    {
        $state->markViewed($when ?? new \DateTimeImmutable());

        return $state;
    }

    private static function replaceMarks(EntryState $state, EntryMarks $marks): EntryState
    {
        $state->replaceMarks($marks);

        return $state;
    }
}
