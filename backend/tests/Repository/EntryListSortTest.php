<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Enum\EntryView;
use App\Repository\EntryListRow;
use App\Repository\EntryListRowMarks;
use App\Repository\EntryListRowSubscription;
use App\Repository\EntryListSort;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntryListSortTest extends TestCase
{
    public function testTheViewedSortReadsTheViewedInstant(): void
    {
        $viewedAt = new \DateTimeImmutable('2026-11-09T10:00:00Z');

        self::assertSame($viewedAt, EntryListSort::ViewedAt->requireInstant($this->row(viewedAt: $viewedAt)));
    }

    public function testTheSharedSortReadsTheSharedInstant(): void
    {
        $sharedAt = new \DateTimeImmutable('2026-11-09T11:00:00Z');

        self::assertSame($sharedAt, EntryListSort::SharedAt->requireInstant($this->row(sharedAt: $sharedAt)));
    }

    public function testTheFavoritedSortReadsTheFavoritedInstant(): void
    {
        $favoritedAt = new \DateTimeImmutable('2026-11-09T12:00:00Z');

        $row = $this->row(favoritedAt: $favoritedAt);

        self::assertSame($favoritedAt, EntryListSort::FavoritedAt->requireInstant($row));
    }

    public function testTheKeptSortReadsTheKeptInstant(): void
    {
        $keptAt = new \DateTimeImmutable('2026-11-09T13:00:00Z');

        self::assertSame($keptAt, EntryListSort::KeptAt->requireInstant($this->row(keptAt: $keptAt)));
    }

    public function testTheFavoritedSortRejectsARowThatWasNeverFavorited(): void
    {
        $this->expectException(\LogicException::class);

        EntryListSort::FavoritedAt->requireInstant($this->row());
    }

    public function testTheKeptSortRejectsARowThatWasNeverKept(): void
    {
        $this->expectException(\LogicException::class);

        EntryListSort::KeptAt->requireInstant($this->row());
    }

    public function testTheFavoritesAndKeptViewsSortByTheirMarkInstants(): void
    {
        self::assertSame(EntryListSort::FavoritedAt, EntryListSort::forView(EntryView::Favorites, null));
        self::assertSame(EntryListSort::KeptAt, EntryListSort::forView(EntryView::Kept, null));
        self::assertSame('es.favoritedAt', EntryListSort::FavoritedAt->orderColumn());
        self::assertSame('es.keptAt', EntryListSort::KeptAt->orderColumn());
    }

    public function testTheLikedViewSortsByItsNewestLike(): void
    {
        $computedSortInstant = new \DateTimeImmutable('2026-11-09T14:00:00Z');
        $row = $this->row(computedSortInstant: $computedSortInstant);

        self::assertSame(EntryListSort::LikedAt, EntryListSort::forView(EntryView::Liked, null));
        self::assertSame($computedSortInstant, EntryListSort::LikedAt->requireInstant($row));
        self::assertStringStartsWith('LATEST_INSTANT(es.likedAt, (SELECT MAX(', EntryListSort::LikedAt->orderColumn());
    }

    public function testTheLikedSortRejectsARowWithoutItsLikeInstant(): void
    {
        $this->expectException(\LogicException::class);

        EntryListSort::LikedAt->requireInstant($this->row());
    }

    public function testTheLabeledViewSortsByItsLatestLabel(): void
    {
        self::assertSame(EntryListSort::LabeledAt, EntryListSort::forView(EntryView::Labeled, null));
        self::assertStringStartsWith('(SELECT MAX(', EntryListSort::LabeledAt->orderColumn());
        self::assertStringContainsString(':labelScopeId', EntryListSort::ScopedLabelAt->orderColumn());
    }

    #[DataProvider('provideComputedSorts')]
    public function testAComputedSortReadsTheComputedInstant(EntryListSort $sort): void
    {
        $labeledAt = new \DateTimeImmutable('2026-12-24T10:00:00Z');

        self::assertSame($labeledAt, $sort->requireInstant($this->row(computedSortInstant: $labeledAt)));
    }

    #[DataProvider('provideComputedSorts')]
    public function testAComputedSortRejectsARowWithoutItsInstant(EntryListSort $sort): void
    {
        $this->expectException(\LogicException::class);

        $sort->requireInstant($this->row());
    }

    /** @return iterable<string, array{EntryListSort}> */
    public static function provideComputedSorts(): iterable
    {
        yield 'the latest label' => [EntryListSort::LabeledAt];
        yield 'one label' => [EntryListSort::ScopedLabelAt];
        yield 'the post time' => [EntryListSort::PostedAt];
    }

    public function testOnlyThePostTimeTheLikeAndTheLabelSortsAreComputed(): void
    {
        self::assertSame(
            [
                EntryListSort::PostedAt,
                EntryListSort::LikedAt,
                EntryListSort::LabeledAt,
                EntryListSort::ScopedLabelAt,
            ],
            array_values(array_filter(
                EntryListSort::cases(),
                static fn (EntryListSort $sort): bool => $sort->isComputed(),
            )),
        );
    }

    public function testTheViewedSortRejectsARowThatWasNeverViewed(): void
    {
        $this->expectException(\LogicException::class);

        EntryListSort::ViewedAt->requireInstant($this->row());
    }

    public function testTheSharedSortRejectsARowThatWasNeverShared(): void
    {
        $this->expectException(\LogicException::class);

        EntryListSort::SharedAt->requireInstant($this->row());
    }

    private function row(
        ?\DateTimeImmutable $viewedAt = null,
        ?\DateTimeImmutable $sharedAt = null,
        ?\DateTimeImmutable $favoritedAt = null,
        ?\DateTimeImmutable $keptAt = null,
        ?\DateTimeImmutable $computedSortInstant = null,
    ): EntryListRow {
        $publishedAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');

        return new EntryListRow(
            entry: new Entry(
                new Feed('https://example.com/feed.xml'),
                'guid',
                'https://example.com/a',
                'A',
                $publishedAt,
                $publishedAt,
            ),
            subscription: new EntryListRowSubscription(1, 'Example'),
            marks: new EntryListRowMarks(
                isHidden: false,
                favoritedAt: $favoritedAt,
                keptAt: $keptAt,
                isLiked: false,
                viewedAt: $viewedAt,
                sharedAt: $sharedAt,
                computedSortInstant: $computedSortInstant,
            ),
            markedReadUntil: null,
        );
    }
}
