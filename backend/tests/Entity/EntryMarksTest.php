<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\EntryMarks;
use PHPUnit\Framework\TestCase;

final class EntryMarksTest extends TestCase
{
    private const string EARLIER = '2026-11-20T10:00:00Z';
    private const string LATER = '2026-11-27T10:00:00Z';

    public function testNoneCarriesNoMark(): void
    {
        $marks = EntryMarks::none();

        self::assertFalse($marks->isFavorite());
        self::assertFalse($marks->isKept());
        self::assertNull($marks->favoritedAt);
        self::assertNull($marks->keptAt);
        self::assertNull($marks->likedAt);
    }

    public function testWithersChangeOnlyTheirOwnMark(): void
    {
        $when = new \DateTimeImmutable(self::EARLIER);

        $marks = EntryMarks::none()->withFavoritedAt($when)->withKeptAt($when)->withoutKept();

        self::assertTrue($marks->isFavorite());
        self::assertFalse($marks->isKept());
    }

    public function testAMergeKeepsTheEarlierLikeWhicheverSideHoldsIt(): void
    {
        $earlier = new \DateTimeImmutable(self::EARLIER);
        $later = new \DateTimeImmutable(self::LATER);

        self::assertEquals($earlier, (new EntryMarks(null, null, $later))->withMergedFrom(
            new EntryMarks(null, null, $earlier),
        )->likedAt);
        self::assertEquals($earlier, (new EntryMarks(null, null, $earlier))->withMergedFrom(
            new EntryMarks(null, null, $later),
        )->likedAt);
    }

    public function testAMergeTakesALikeFromEitherSideAlone(): void
    {
        $likedAt = new \DateTimeImmutable(self::LATER);

        $liked = new EntryMarks(null, null, $likedAt);

        self::assertEquals($likedAt, EntryMarks::none()->withMergedFrom($liked)->likedAt);
        self::assertEquals($likedAt, $liked->withMergedFrom(EntryMarks::none())->likedAt);
        self::assertNull(EntryMarks::none()->withMergedFrom(EntryMarks::none())->likedAt);
    }

    public function testAMergeKeepsEitherSidesMarks(): void
    {
        $when = new \DateTimeImmutable(self::EARLIER);

        $merged = (new EntryMarks($when, null, null))->withMergedFrom(new EntryMarks(null, $when, null));

        self::assertTrue($merged->isFavorite());
        self::assertTrue($merged->isKept());
    }

    public function testMergeKeepsTheEarlierFavoritedAndKeptInstants(): void
    {
        $earlier = new \DateTimeImmutable(self::EARLIER);
        $later = new \DateTimeImmutable(self::LATER);

        $merged = (new EntryMarks($later, $earlier, null))->withMergedFrom(new EntryMarks($earlier, $later, null));

        self::assertEquals($earlier, $merged->favoritedAt);
        self::assertEquals($earlier, $merged->keptAt);
    }

    public function testFavoritingAnUnmarkedEntryStampsTheGivenInstant(): void
    {
        $when = new \DateTimeImmutable(self::EARLIER);

        self::assertEquals($when, EntryMarks::none()->withFavoritedAt($when)->favoritedAt);
    }

    public function testFavoritingAgainKeepsTheFirstInstant(): void
    {
        $first = new \DateTimeImmutable(self::EARLIER);

        $marks = EntryMarks::none()->withFavoritedAt($first)->withFavoritedAt(new \DateTimeImmutable(self::LATER));

        self::assertEquals($first, $marks->favoritedAt);
    }

    public function testUnfavoritingClearsTheInstant(): void
    {
        $marks = EntryMarks::none()->withFavoritedAt(new \DateTimeImmutable(self::EARLIER))->withoutFavorite();

        self::assertNull($marks->favoritedAt);
    }

    public function testKeepingAnUnmarkedEntryStampsTheGivenInstant(): void
    {
        $when = new \DateTimeImmutable(self::EARLIER);

        self::assertEquals($when, EntryMarks::none()->withKeptAt($when)->keptAt);
    }

    public function testKeepingAgainKeepsTheFirstInstant(): void
    {
        $first = new \DateTimeImmutable(self::EARLIER);

        $marks = EntryMarks::none()->withKeptAt($first)->withKeptAt(new \DateTimeImmutable(self::LATER));

        self::assertEquals($first, $marks->keptAt);
    }

    public function testUnkeepingClearsTheInstant(): void
    {
        $marks = EntryMarks::none()->withKeptAt(new \DateTimeImmutable(self::EARLIER))->withoutKept();

        self::assertNull($marks->keptAt);
    }

    public function testALikeTakesItsInstant(): void
    {
        $likedAt = new \DateTimeImmutable(self::LATER);

        $marks = EntryMarks::none()->withFavoritedAt($likedAt)->withLikedAt($likedAt);

        self::assertEquals($likedAt, $marks->likedAt);
        self::assertTrue($marks->isFavorite());
    }

    public function testALikeAgainKeepsTheEarlierInstant(): void
    {
        $earlier = new \DateTimeImmutable(self::EARLIER);

        $marks = (new EntryMarks(null, null, $earlier))->withLikedAt(new \DateTimeImmutable(self::LATER));

        self::assertEquals($earlier, $marks->likedAt);
    }

    public function testALikeBeforeTheStoredOneTakesTheEarlierInstant(): void
    {
        $earlier = new \DateTimeImmutable(self::EARLIER);

        $marks = (new EntryMarks(null, null, new \DateTimeImmutable(self::LATER)))->withLikedAt($earlier);

        self::assertEquals($earlier, $marks->likedAt);
    }

    public function testWithoutLikeDropsOnlyTheLike(): void
    {
        $when = new \DateTimeImmutable(self::EARLIER);

        $marks = (new EntryMarks($when, $when, new \DateTimeImmutable(self::LATER)))->withoutLike();

        self::assertNull($marks->likedAt);
        self::assertTrue($marks->isFavorite());
        self::assertTrue($marks->isKept());
    }

    public function testTheLastSavedDateIsTheLaterOfFavoriteAndKept(): void
    {
        $earlier = new \DateTimeImmutable(self::EARLIER);
        $later = new \DateTimeImmutable(self::LATER);

        self::assertEquals($later, (new EntryMarks($earlier, $later, null))->findLastSavedAt());
        self::assertEquals($later, (new EntryMarks($later, $earlier, null))->findLastSavedAt());
    }

    public function testTheLastSavedDateIsTheOnlyOneSetAndNeverTheLikes(): void
    {
        $saved = new \DateTimeImmutable(self::EARLIER);
        $liked = new \DateTimeImmutable(self::LATER);

        self::assertEquals($saved, (new EntryMarks($saved, null, $liked))->findLastSavedAt());
        self::assertEquals($saved, (new EntryMarks(null, $saved, $liked))->findLastSavedAt());
        self::assertNull((new EntryMarks(null, null, $liked))->findLastSavedAt());
    }
}
