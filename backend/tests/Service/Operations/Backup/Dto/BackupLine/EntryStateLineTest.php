<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\EntryState;
use App\Entity\Label;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Tests\Support\BackupLineRecords;
use App\Tests\Support\SerializesBackupLines;
use App\Tests\Support\StateMarks;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EntryStateLineTest extends KernelTestCase
{
    use SerializesBackupLines;

    public function testItWritesAMarkedStateWithItsInstantsInUtc(): void
    {
        $state = new EntryState(BackupLineRecords::user(), BackupLineRecords::entry());
        $state->hide(new \DateTimeImmutable('2026-08-04T10:00:00+02:00'));
        StateMarks::markFavorite($state, new \DateTimeImmutable('2026-08-05T12:00:00+02:00'));
        $state->markViewed(new \DateTimeImmutable('2026-08-04T08:30:00Z'));

        self::assertSame(
            sprintf(
                '{"kind":"entryState","feedUrl":"https://one.example/rss","guidHash":"%s","isHidden":true,'
                . '"hiddenAt":"2026-08-04T08:00:00+00:00","isViewed":true,'
                . '"viewedAt":"2026-08-04T08:30:00+00:00","marks":{"favoritedAt":"2026-08-05T10:00:00+00:00",'
                . '"keptAt":null,"likedAt":null},"labels":["Read later","Work"]}',
                $state->getEntry()->getGuidHash(),
            ),
            self::lines()->formatLine(
                EntryStateLine::fromState($state, 'https://one.example/rss', ['Read later', 'Work']),
            ),
        );
    }

    public function testAKeptStateWritesItsKeptDateAndNoLegacyFlag(): void
    {
        $state = new EntryState(BackupLineRecords::user(), BackupLineRecords::entry());
        StateMarks::markKept($state, new \DateTimeImmutable('2026-08-06T09:00:00Z'));

        self::assertSame(
            sprintf(
                '{"kind":"entryState","feedUrl":"https://one.example/rss","guidHash":"%s","isHidden":false,'
                . '"hiddenAt":null,"isViewed":false,"viewedAt":null,'
                . '"marks":{"favoritedAt":null,"keptAt":"2026-08-06T09:00:00+00:00","likedAt":null},"labels":[]}',
                $state->getEntry()->getGuidHash(),
            ),
            self::lines()->formatLine(EntryStateLine::fromState($state, 'https://one.example/rss', [])),
        );
    }

    public function testALikedStateRoundTripsItsInstant(): void
    {
        $state = new EntryState(BackupLineRecords::user(), BackupLineRecords::entry());
        StateMarks::markLiked($state, new \DateTimeImmutable('2026-11-27T10:00:00+01:00'));

        $written = self::lines()->formatLine(EntryStateLine::fromState($state, 'https://one.example/rss', []));
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($written, true, flags: JSON_THROW_ON_ERROR);
        $line = self::lines()->requireLine(EntryStateLine::class, $decoded);

        self::assertStringContainsString('"likedAt":"2026-11-27T09:00:00+00:00"', $written);
        self::assertEquals(new \DateTimeImmutable('2026-11-27T09:00:00Z'), $line->marks->likedAt);
    }

    public function testAFavouritedAndKeptStateRoundTripsBothDates(): void
    {
        $state = new EntryState(BackupLineRecords::user(), BackupLineRecords::entry());
        StateMarks::markFavorite($state, new \DateTimeImmutable('2026-08-05T12:00:00+02:00'));
        StateMarks::markKept($state, new \DateTimeImmutable('2026-08-06T09:00:00Z'));

        $written = self::lines()->formatLine(EntryStateLine::fromState($state, 'https://one.example/rss', []));
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($written, true, flags: JSON_THROW_ON_ERROR);
        $line = self::lines()->requireLine(EntryStateLine::class, $decoded);

        self::assertEquals(new \DateTimeImmutable('2026-08-05T10:00:00Z'), $line->marks->favoritedAt);
        self::assertEquals(new \DateTimeImmutable('2026-08-06T09:00:00Z'), $line->marks->keptAt);
        self::assertStringNotContainsString('isFavorite', $written);
        self::assertStringNotContainsString('legacy', $written);
    }

    public function testALegacyFlagReadsIntoTheMarks(): void
    {
        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith(['isKept' => true]));

        self::assertTrue($line->marks->legacyFavorite);
        self::assertTrue($line->marks->legacyKept);
        self::assertNull($line->marks->favoritedAt);
    }

    public function testAFalseLegacyFlagReadsAsNoMark(): void
    {
        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith(['isFavorite' => false]));

        self::assertFalse($line->marks->legacyFavorite);
        self::assertFalse($line->marks->legacyKept);
    }

    public function testALineWithTheNestedMarksReadsThem(): void
    {
        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([
            'marks' => ['favoritedAt' => '2026-08-05T10:00:00+00:00', 'keptAt' => null, 'likedAt' => null],
        ]));

        self::assertEquals(new \DateTimeImmutable('2026-08-05T10:00:00Z'), $line->marks->favoritedAt);
        self::assertNull($line->marks->keptAt);
    }

    public function testANonBooleanLegacyFlagIsRefused(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Field "isKept" is not a boolean.');

        self::lines()->requireLine(EntryStateLine::class, self::lineWith(['isKept' => 'yes']));
    }

    public function testADatedMarkWinsOverALegacyFlag(): void
    {
        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([
            'favoritedAt' => '2026-08-05T10:00:00+00:00',
        ]));

        self::assertEquals(new \DateTimeImmutable('2026-08-05T10:00:00Z'), $line->marks->favoritedAt);
        self::assertTrue($line->marks->legacyFavorite);
    }

    public function testANestedDateWinsOverAFlatOneAndANestedNullTakesTheFlatOne(): void
    {
        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([
            'favoritedAt' => '2026-08-01T00:00:00+00:00',
            'keptAt' => '2026-08-02T00:00:00+00:00',
            'marks' => ['favoritedAt' => '2026-08-05T10:00:00+00:00', 'keptAt' => null],
        ]));

        self::assertEquals(new \DateTimeImmutable('2026-08-05T10:00:00Z'), $line->marks->favoritedAt);
        self::assertEquals(new \DateTimeImmutable('2026-08-02T00:00:00Z'), $line->marks->keptAt);
    }

    public function testALineWrittenBeforeLikesHaveNoLikedAt(): void
    {
        self::assertNull(self::lines()->requireLine(EntryStateLine::class, self::lineWith([]))->marks->likedAt);
    }

    public function testLineWithoutLabelsRestores(): void
    {
        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([]));

        self::assertSame([], $line->labels);
    }

    public function testALineReadsItsLabelNames(): void
    {
        self::assertSame(['Work', 'Read later'], self::lines()->requireLine(EntryStateLine::class, self::lineWith([
            'labels' => ['Work', 'Read later'],
        ]))->labels);
    }

    public function testLabelsLeftAfterDroppingBlankOnesFormAList(): void
    {
        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([
            'labels' => ['   ', 'Work', '', 'Read later'],
        ]));

        self::assertSame(['Work', 'Read later'], $line->labels);
    }

    public function testALabelNameOfExactlyTheMaximumLengthIsKept(): void
    {
        $name = str_repeat('x', Label::NAME_MAX_LENGTH);

        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([
            'labels' => [$name, $name . 'x'],
        ]));

        self::assertSame([$name], $line->labels);
    }

    public function testALabelNameCountsCharactersNotBytes(): void
    {
        $name = str_repeat('é', Label::NAME_MAX_LENGTH);

        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([
            'labels' => [$name, $name . 'é'],
        ]));

        self::assertSame([$name], $line->labels);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private static function lineWith(array $extra): array
    {
        return [
            'kind' => 'entryState',
            'feedUrl' => 'https://one.example/rss',
            'guidHash' => 'hash',
            'isHidden' => false,
            'isFavorite' => true,
            'isKept' => false,
            'hiddenAt' => null,
            'isViewed' => false,
            'viewedAt' => null,
            ...$extra,
        ];
    }
}
