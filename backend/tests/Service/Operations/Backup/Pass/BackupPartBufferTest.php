<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Pass;

use App\Service\Operations\Backup\Dto\BackupLine\BackedUpMarks;
use App\Service\Operations\Backup\Dto\BackupLine\BackupHeader;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryShareLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Dto\BackupLine\FooterLine;
use App\Service\Operations\Backup\Model\BackupProvenanceModel;
use App\Service\Operations\Backup\Pass\BackupPartBuffer;
use App\Service\Operations\Backup\Support\BackupSchema;
use App\Tests\Support\SerializesBackupLines;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BackupPartBufferTest extends KernelTestCase
{
    use SerializesBackupLines;

    public function testDrainWritesHeaderEntriesThenStatesThenSharesThenTheFooter(): void
    {
        $buffer = self::buffer();
        $buffer->add(self::entryLine('hash-1'), self::stateLine('hash-1'));
        $buffer->add(self::entryLine('hash-2'), null);
        $buffer->addShare(self::shareLine('hash-2'));

        self::assertSame(2, $buffer->entryCount());
        self::assertSame(1, $buffer->entryStateCount());
        self::assertSame(1, $buffer->entryShareCount());

        $part = $buffer->drainPart();
        $lines = explode("\n", rtrim((string) gzdecode($part->gzipBytes), "\n"));

        self::assertSame([
            self::lines()->formatLine(BackupHeader::entryPart(self::provenance(), 1)),
            self::lines()->formatLine(self::entryLine('hash-1')),
            self::lines()->formatLine(self::entryLine('hash-2')),
            self::lines()->formatLine(self::stateLine('hash-1')),
            self::lines()->formatLine(self::shareLine('hash-2')),
            self::lines()->formatLine(FooterLine::fromCounts([
                BackupSchema::KIND_ENTRY => 2,
                BackupSchema::KIND_ENTRY_STATE => 1,
                BackupSchema::KIND_ENTRY_SHARE => 1,
            ])),
        ], $lines);
        self::assertTrue($buffer->isEmpty());
    }

    public function testDrainEndsThePartWithANewlineAfterTheFooter(): void
    {
        $buffer = self::buffer();
        $buffer->add(self::entryLine('hash-1'), null);

        self::assertStringEndsWith(
            "\n" . self::lines()->formatLine(FooterLine::fromCounts([BackupSchema::KIND_ENTRY => 1])) . "\n",
            (string) gzdecode($buffer->drainPart()->gzipBytes),
        );
    }

    public function testEachDrainNumbersTheNextPart(): void
    {
        $buffer = self::buffer();
        $buffer->add(self::entryLine('hash-1'), null);
        $first = $buffer->drainPart();
        $buffer->add(self::entryLine('hash-2'), null);
        $second = $buffer->drainPart();

        self::assertSame('001-entries.ndjson.gz', $first->memberName);
        self::assertSame('002-entries.ndjson.gz', $second->memberName);
        self::assertStringStartsWith(
            self::lines()->formatLine(BackupHeader::entryPart(self::provenance(), 2)) . "\n",
            (string) gzdecode($second->gzipBytes),
        );
        self::assertSame(2, $buffer->partsWritten());
    }

    public function testItIsFullAtTheEntryBudget(): void
    {
        $buffer = self::buffer();
        for ($index = 1; $index < BackupPartBuffer::MAX_ENTRIES; ++$index) {
            $buffer->add(self::entryLine('hash'), null);
        }
        self::assertFalse($buffer->isFull());
        $buffer->add(self::entryLine('hash'), null);
        self::assertTrue($buffer->isFull());
    }

    public function testItIsFullAtTheByteBudget(): void
    {
        $justUnder = self::buffer();
        $justUnder->add(self::entryLineOfBytes(BackupPartBuffer::MAX_BYTES - 1), null);
        self::assertFalse($justUnder->isFull());

        $atBudget = self::buffer();
        $atBudget->add(self::entryLineOfBytes(BackupPartBuffer::MAX_BYTES), null);
        self::assertTrue($atBudget->isFull());
    }

    public function testAStateLineCountsAgainstTheByteBudget(): void
    {
        $smallEntry = self::entryLine('hash-2');
        $state = self::stateLine('hash-2');
        $smallBytes = \strlen(self::lines()->formatLine($smallEntry)) + \strlen(self::lines()->formatLine($state));
        $buffer = self::buffer();
        $buffer->add(self::entryLineOfBytes(BackupPartBuffer::MAX_BYTES - $smallBytes), null);
        self::assertFalse($buffer->isFull());

        $buffer->add($smallEntry, $state);

        self::assertTrue($buffer->isFull());
    }

    public function testAShareLineCountsAgainstTheByteBudget(): void
    {
        $share = self::shareLine('hash');
        $shareBytes = \strlen(self::lines()->formatLine($share));
        $buffer = self::buffer();
        $buffer->add(self::entryLineOfBytes(BackupPartBuffer::MAX_BYTES - $shareBytes), null);
        self::assertFalse($buffer->isFull());

        $buffer->addShare($share);

        self::assertTrue($buffer->isFull());
    }

    private static function buffer(): BackupPartBuffer
    {
        return new BackupPartBuffer(self::lines(), self::provenance());
    }

    private static function provenance(): BackupProvenanceModel
    {
        return new BackupProvenanceModel(
            'b4c1d2e3f4a5b6c7',
            new \DateTimeImmutable('2026-03-04T05:06:07+00:00'),
            'https://source.example',
            'source@example.com',
        );
    }

    private static function entryLineOfBytes(int $bytes): EntryLine
    {
        $empty = self::entryLine('hash')->withContentHtml('');
        $line = $empty->withContentHtml(str_repeat('a', $bytes - \strlen(self::lines()->formatLine($empty))));
        self::assertSame($bytes, \strlen(self::lines()->formatLine($line)));

        return $line;
    }

    private static function entryLine(string $guidHash): EntryLine
    {
        $instant = new \DateTimeImmutable('2026-03-04T05:06:07+00:00');

        return new EntryLine(
            'https://example.com/feed.xml',
            'guid-' . $guidHash,
            $guidHash,
            null,
            'Title',
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $instant,
            $instant,
        );
    }

    private static function stateLine(string $guidHash): EntryStateLine
    {
        return new EntryStateLine(
            'https://example.com/feed.xml',
            $guidHash,
            true,
            null,
            false,
            null,
            new BackedUpMarks(),
            [],
        );
    }

    private static function shareLine(string $guidHash): EntryShareLine
    {
        return new EntryShareLine(
            'https://example.com/feed.xml',
            $guidHash,
            new \DateTimeImmutable('2026-03-04T05:06:07+00:00'),
        );
    }
}
