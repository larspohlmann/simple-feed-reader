<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\EntryState;
use App\Entity\Label;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Service\Operations\Backup\Dto\BackupLine\BackedUpLabel;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Tests\Support\BackupLineRecords;
use App\Tests\Support\SerializesBackupLines;
use App\Tests\Support\StateMarks;
use PHPUnit\Framework\Attributes\DataProvider;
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
                . '"keptAt":null,"likedAt":null},"datedLabels":['
                . '{"name":"Read later","labeledAt":"2026-08-05T10:00:00+00:00"},'
                . '{"name":"Work","labeledAt":"2026-08-06T09:00:00+00:00"}]}',
                $state->getEntry()->getGuidHash(),
            ),
            self::lines()->formatLine(
                EntryStateLine::fromState($state, 'https://one.example/rss', [
                    new NamedLabelModel('Read later', new \DateTimeImmutable('2026-08-05T12:00:00+02:00')),
                    new NamedLabelModel('Work', new \DateTimeImmutable('2026-08-06T09:00:00Z')),
                ]),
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
                . '"marks":{"favoritedAt":null,"keptAt":"2026-08-06T09:00:00+00:00","likedAt":null},"datedLabels":[]}',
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

    public function testALineWithDatedLabelsReadsAndWritesThemUnchanged(): void
    {
        $datedLabels = [['name' => '2024', 'labeledAt' => '2026-12-01T08:00:00+00:00']];

        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith(['datedLabels' => $datedLabels]));
        $written = json_decode(self::lines()->formatLine($line), true, flags: JSON_THROW_ON_ERROR);

        self::assertEquals(
            [new BackedUpLabel('2024', new \DateTimeImmutable('2026-12-01T08:00:00Z'))],
            $line->datedLabels,
        );
        self::assertIsArray($written);
        self::assertSame($datedLabels, $written['datedLabels']);
        self::assertArrayNotHasKey('labels', $written);
    }

    public function testLineWithoutLabelsRestores(): void
    {
        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([]));

        self::assertSame([], $line->datedLabels);
    }

    public function testALegacyLabelListReadsWithoutDates(): void
    {
        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith(['labels' => ['Work', 'Read later']]));

        self::assertEquals(
            [new BackedUpLabel('Work', null), new BackedUpLabel('Read later', null)],
            $line->datedLabels,
        );
    }

    public function testDatedLabelsWinOverTheLegacyList(): void
    {
        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([
            'labels' => ['Old'],
            'datedLabels' => [['name' => 'Work', 'labeledAt' => null]],
        ]));

        self::assertEquals([new BackedUpLabel('Work', null)], $line->datedLabels);
    }

    public function testLabelsLeftAfterDroppingBlankOnesFormAList(): void
    {
        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([
            'datedLabels' => [
                ['name' => '   ', 'labeledAt' => null],
                ['name' => ' Work ', 'labeledAt' => '2026-12-01T08:00:00+00:00'],
                ['name' => '', 'labeledAt' => null],
                ['name' => 'Read later', 'labeledAt' => null],
            ],
        ]));

        self::assertEquals(
            [
                new BackedUpLabel('Work', new \DateTimeImmutable('2026-12-01T08:00:00Z')),
                new BackedUpLabel('Read later', null),
            ],
            $line->datedLabels,
        );
    }

    public function testALabelNameOfExactlyTheMaximumLengthIsKept(): void
    {
        $name = str_repeat('x', Label::NAME_MAX_LENGTH);

        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([
            'labels' => [$name, $name . 'x'],
        ]));

        self::assertEquals([new BackedUpLabel($name, null)], $line->datedLabels);
    }

    public function testALabelNameCountsCharactersNotBytes(): void
    {
        $name = str_repeat('é', Label::NAME_MAX_LENGTH);

        $line = self::lines()->requireLine(EntryStateLine::class, self::lineWith([
            'labels' => [$name, $name . 'é'],
        ]));

        self::assertEquals([new BackedUpLabel($name, null)], $line->datedLabels);
    }

    public function testADatedLabelKeepsItsDateWhateverTheMarks(): void
    {
        self::assertSame('2026-12-01', $this->readLabeledDay([
            'datedLabels' => [['name' => 'Work', 'labeledAt' => '2026-12-01T08:00:00+00:00']],
            'marks' => ['favoritedAt' => '2026-10-01T08:00:00+00:00', 'keptAt' => '2026-12-05T08:00:00+00:00'],
        ]));
    }

    /** @param array<string, string|null> $marks */
    #[DataProvider('marksAndTheDateAnUndatedLabelTakes')]
    public function testAnUndatedLabelTakesTheLaterMarkDate(array $marks, string $expectedDay): void
    {
        self::assertSame($expectedDay, $this->readLabeledDay(['labels' => ['Work'], 'marks' => $marks]));
    }

    /** @return iterable<string, array{array<string, string|null>, string}> */
    public static function marksAndTheDateAnUndatedLabelTakes(): iterable
    {
        $favorited = '2026-10-01T08:00:00+00:00';
        $kept = '2026-10-05T08:00:00+00:00';

        yield 'both, kept later' => [['favoritedAt' => $favorited, 'keptAt' => $kept], '2026-10-05'];
        yield 'both, favorited later' => [['favoritedAt' => $kept, 'keptAt' => $favorited], '2026-10-05'];
        yield 'only favorited' => [['favoritedAt' => $favorited, 'keptAt' => null], '2026-10-01'];
        yield 'only kept' => [['favoritedAt' => null, 'keptAt' => $kept], '2026-10-05'];
        yield 'neither' => [['favoritedAt' => null, 'keptAt' => null], '2026-09-01'];
        yield 'only liked' => [['likedAt' => $kept], '2026-09-01'];
    }

    /** @param array<string, mixed> $extra */
    private function readLabeledDay(array $extra): string
    {
        $line = self::lines()->requireLine(
            EntryStateLine::class,
            self::lineWith(['isFavorite' => false, ...$extra]),
        );
        $labels = $line->toNamedLabels(new \DateTimeImmutable('2026-09-01T00:00:00Z'));

        self::assertCount(1, $labels);
        self::assertSame('Work', $labels[0]->name);

        return $labels[0]->labeledAt->format('Y-m-d');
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
