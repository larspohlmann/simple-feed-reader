<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Dto;

use App\Entity\Label;
use App\Entity\LabelStyle;
use App\Service\Operations\Backup\Dto\LabelLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Tests\Support\BackupLineRecords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LabelLineTest extends TestCase
{
    public function testItWritesItsLineInTheBackupFormat(): void
    {
        $label = new Label(BackupLineRecords::user(), 'Work');
        $label->setPosition(2);

        self::assertSame(
            '{"kind":"label","name":"Work","position":2,"color":null,"icon":null}',
            LabelLine::fromLabel($label)->toBackupLine(),
        );
    }

    public function testItReadsANameOfTheLongestLengthALabelHolds(): void
    {
        $name = str_repeat('ä', Label::NAME_MAX_LENGTH);

        $line = LabelLine::fromLine(['kind' => 'label', 'name' => $name, 'position' => 3]);

        self::assertSame($name, $line->name);
        self::assertSame(3, $line->position);
    }

    /** @return iterable<string, array{string}> */
    public static function namesNoLabelHolds(): iterable
    {
        yield 'an empty name' => [''];
        yield 'a name of only whitespace' => ["  \t "];
        yield 'a name one character too long' => [str_repeat('a', Label::NAME_MAX_LENGTH + 1)];
    }

    #[DataProvider('namesNoLabelHolds')]
    public function testANameNoLabelHoldsRefusesTheFile(string $name): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Field "name" of a label must hold 1 to 60 characters.');

        LabelLine::fromLine(['kind' => 'label', 'name' => $name, 'position' => 0]);
    }

    public function testItTrimsTheNameItReads(): void
    {
        $line = LabelLine::fromLine(['kind' => 'label', 'name' => ' Work ', 'position' => 0]);

        self::assertSame('Work', $line->name);
    }

    public function testRoundTripsStyle(): void
    {
        $label = new Label(BackupLineRecords::user(), 'Rezepte');
        $label->restyle(new LabelStyle('#ff8800', 'restaurant'));

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(LabelLine::fromLabel($label)->toBackupLine(), true, flags: \JSON_THROW_ON_ERROR);
        $line = LabelLine::fromLine($decoded);

        self::assertSame('#ff8800', $line->style->color);
        self::assertSame('restaurant', $line->style->icon);
    }

    public function testOldLineWithoutStyleReadsUnstyled(): void
    {
        $line = LabelLine::fromLine(['kind' => 'label', 'name' => 'Work', 'position' => 0]);

        self::assertEquals(new LabelStyle(null, null), $line->style);
    }
}
