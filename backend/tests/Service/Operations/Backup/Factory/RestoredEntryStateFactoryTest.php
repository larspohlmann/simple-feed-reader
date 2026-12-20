<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Factory;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\User;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Factory\RestoredEntryStateFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class RestoredEntryStateFactoryTest extends TestCase
{
    private const string RESTORED_AT = '2026-08-20 00:00:00';

    public function testAFavoriteKeptViewedLineRestoresAllThree(): void
    {
        $viewedAt = new \DateTimeImmutable('2026-08-10 10:00:00');

        $line = $this->line(favorite: true, kept: true, viewedAt: $viewedAt);
        $state = $this->factory()->create($this->user(), $this->entry(), $line);

        self::assertTrue($state->isFavorite());
        self::assertTrue($state->isKept());
        self::assertTrue($state->isViewed());
        self::assertSame($viewedAt, $state->getViewedAt());
    }

    public function testRestoresTheFavoritedAndKeptDates(): void
    {
        $favoritedAt = new \DateTimeImmutable('2026-08-12 09:00:00');
        $keptAt = new \DateTimeImmutable('2026-08-13 10:00:00');

        $line = $this->line(
            favorite: false,
            kept: false,
            viewedAt: null,
            viewed: false,
            favoritedAt: $favoritedAt,
            keptAt: $keptAt,
        );
        $state = $this->factory()->create($this->user(), $this->entry(), $line);

        self::assertEquals($favoritedAt, $state->getFavoritedAt());
        self::assertEquals($keptAt, $state->getKeptAt());
    }

    public function testAnUndatedMarkRestoresWithTheEntryPublishDate(): void
    {
        $entry = $this->entry();

        $line = $this->line(favorite: true, kept: true, viewedAt: null, viewed: false);
        $state = $this->factory()->create($this->user(), $entry, $line);

        self::assertEquals($entry->getEffectiveDate(), $state->getFavoritedAt());
        self::assertEquals($entry->getEffectiveDate(), $state->getKeptAt());
    }

    public function testADatedMarkWinsOverTheLegacyFlag(): void
    {
        $favoritedAt = new \DateTimeImmutable('2026-08-12 09:00:00');

        $line = $this->line(favorite: true, kept: false, viewedAt: null, viewed: false, favoritedAt: $favoritedAt);
        $state = $this->factory()->create($this->user(), $this->entry(), $line);

        self::assertEquals($favoritedAt, $state->getFavoritedAt());
    }

    public function testAPlainLineRestoresNoMark(): void
    {
        $line = $this->line(favorite: false, kept: false, viewedAt: null, viewed: false);
        $state = $this->factory()->create($this->user(), $this->entry(), $line);

        self::assertFalse($state->isFavorite());
        self::assertFalse($state->isKept());
        self::assertFalse($state->isViewed());
    }

    public function testALikedLineRestoresItsInstant(): void
    {
        $likedAt = new \DateTimeImmutable('2026-11-27 10:00:00');

        $line = $this->line(favorite: false, kept: false, viewedAt: null, viewed: false, likedAt: $likedAt);
        $state = $this->factory()->create($this->user(), $this->entry(), $line);

        self::assertEquals($likedAt, $state->getLikedAt());
    }

    public function testALineWithoutALikeRestoresNone(): void
    {
        $line = $this->line(favorite: false, kept: false, viewedAt: null, viewed: false);

        self::assertFalse($this->factory()->create($this->user(), $this->entry(), $line)->isLiked());
    }

    public function testAViewedLineWithoutItsTimeTakesTheRestoresOwn(): void
    {
        $line = $this->line(favorite: false, kept: false, viewedAt: null);
        $state = $this->factory()->create($this->user(), $this->entry(), $line);

        self::assertSame(
            (new \DateTimeImmutable(self::RESTORED_AT, new \DateTimeZone('UTC')))->format(\DATE_ATOM),
            $state->getViewedAt()?->format(\DATE_ATOM),
        );
    }

    private function factory(): RestoredEntryStateFactory
    {
        return new RestoredEntryStateFactory(new MockClock(self::RESTORED_AT, 'UTC'));
    }

    private function user(): User
    {
        return new User('state-restorer@example.test', new \DateTimeImmutable('2026-08-01'));
    }

    private function entry(): Entry
    {
        $at = new \DateTimeImmutable('2026-08-01 12:00:00');

        return new Entry(new Feed('https://restored.example/feed.xml'), 'guid-1', null, 'An entry', $at, $at);
    }

    private function line(
        bool $favorite,
        bool $kept,
        ?\DateTimeImmutable $viewedAt,
        bool $viewed = true,
        ?\DateTimeImmutable $likedAt = null,
        ?\DateTimeImmutable $favoritedAt = null,
        ?\DateTimeImmutable $keptAt = null,
    ): EntryStateLine {
        return new EntryStateLine(
            feedUrl: 'https://restored.example/feed.xml',
            guidHash: hash('sha256', 'guid-1'),
            isHidden: false,
            hiddenAt: null,
            isViewed: $viewed,
            viewedAt: $viewedAt,
            likedAt: $likedAt,
            labels: [],
            favoritedAt: $favoritedAt ?? ($favorite ? new \DateTimeImmutable('@0') : null),
            keptAt: $keptAt ?? ($kept ? new \DateTimeImmutable('@0') : null),
        );
    }
}
