<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\Label;
use App\Entity\LabelStyle;
use App\Service\Operations\Backup\Dto\BackupLine\LabelLine;
use App\Tests\Support\BackupLineRecords;
use App\Tests\Support\SerializesBackupLines;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class LabelLineTest extends KernelTestCase
{
    use SerializesBackupLines;

    public function testItWritesItsLineInTheBackupFormat(): void
    {
        $label = new Label(BackupLineRecords::user(), 'Work');
        $label->setPosition(2);

        self::assertSame(
            '{"kind":"label","name":"Work","position":2,"color":null,"icon":null}',
            self::lines()->formatLine(LabelLine::fromLabel($label)),
        );
    }

    public function testItReadsANameOfTheLongestLengthALabelHolds(): void
    {
        $name = str_repeat('ä', Label::NAME_MAX_LENGTH);

        $line = self::parseLabel(['kind' => 'label', 'name' => $name, 'position' => 3]);

        self::assertSame($name, $line->name);
        self::assertSame(3, $line->position);
    }

    public function testRoundTripsStyle(): void
    {
        $label = new Label(BackupLineRecords::user(), 'Rezepte');
        $label->restyle(new LabelStyle('#ff8800', 'restaurant'));

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(
            self::lines()->formatLine(LabelLine::fromLabel($label)),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        $line = self::parseLabel($decoded);

        self::assertSame('#ff8800', $line->color);
        self::assertSame('restaurant', $line->icon);
        self::assertEquals(new LabelStyle('#ff8800', 'restaurant'), $line->style());
    }

    public function testOldLineWithoutStyleReadsUnstyled(): void
    {
        $line = self::parseLabel(['kind' => 'label', 'name' => 'Work', 'position' => 0]);

        self::assertEquals(new LabelStyle(null, null), $line->style());
    }

    /** @param array<string, mixed> $decoded */
    private static function parseLabel(array $decoded): LabelLine
    {
        $line = self::lines()->parseLine($decoded);
        self::assertInstanceOf(LabelLine::class, $line);

        return $line;
    }
}
