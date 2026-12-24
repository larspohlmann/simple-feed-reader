<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Repository\EntryListRowMarks;
use PHPUnit\Framework\TestCase;

final class EntryListRowMarksTest extends TestCase
{
    public function testMarkInstantsMakeTheEntryFavoritedAndKept(): void
    {
        $marks = new EntryListRowMarks(
            isHidden: false,
            favoritedAt: new \DateTimeImmutable('2026-11-09T10:00:00Z'),
            keptAt: new \DateTimeImmutable('2026-11-09T11:00:00Z'),
            isLiked: false,
            viewedAt: null,
            sharedAt: null,
            computedSortInstant: null,
        );

        self::assertTrue($marks->isFavorite());
        self::assertTrue($marks->isKept());
    }

    public function testNoMarkInstantsLeaveTheEntryUnfavoritedAndUnkept(): void
    {
        $marks = new EntryListRowMarks(
            isHidden: false,
            favoritedAt: null,
            keptAt: null,
            isLiked: false,
            viewedAt: null,
            sharedAt: null,
            computedSortInstant: null,
        );

        self::assertFalse($marks->isFavorite());
        self::assertFalse($marks->isKept());
    }

    public function testAViewInstantMakesTheEntryViewed(): void
    {
        $marks = new EntryListRowMarks(
            isHidden: false,
            favoritedAt: null,
            keptAt: null,
            isLiked: false,
            viewedAt: new \DateTimeImmutable('2026-11-09T10:00:00Z'),
            sharedAt: null,
            computedSortInstant: null,
        );

        self::assertTrue($marks->isViewed());
    }

    public function testNoViewInstantLeavesTheEntryUnviewed(): void
    {
        $marks = new EntryListRowMarks(
            isHidden: false,
            favoritedAt: null,
            keptAt: null,
            isLiked: false,
            viewedAt: null,
            sharedAt: null,
            computedSortInstant: null,
        );

        self::assertFalse($marks->isViewed());
    }

    public function testAShareInstantMakesTheEntryShared(): void
    {
        $marks = new EntryListRowMarks(
            isHidden: false,
            favoritedAt: null,
            keptAt: null,
            isLiked: false,
            viewedAt: null,
            sharedAt: new \DateTimeImmutable('2026-11-09T10:00:00Z'),
            computedSortInstant: null,
        );

        self::assertTrue($marks->isShared());
    }

    public function testNoShareInstantLeavesTheEntryUnshared(): void
    {
        $marks = new EntryListRowMarks(
            isHidden: false,
            favoritedAt: null,
            keptAt: null,
            isLiked: false,
            viewedAt: null,
            sharedAt: null,
            computedSortInstant: null,
        );

        self::assertFalse($marks->isShared());
    }
}
