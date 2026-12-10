<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Enum\Theme;
use App\Service\Operations\Backup\BackupLineSerializer;
use App\Service\Operations\Backup\Dto\BackupLine\EntryShareLine;
use App\Service\Operations\Backup\Dto\BackupLine\SavedSearchLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Tests\Support\SerializesBackupLines;
use App\Tests\Support\ThemedBackupLine;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorMapping;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

final class BackupLineSerializerTest extends KernelTestCase
{
    use SerializesBackupLines;

    private const array SAVED_SEARCH = [
        'kind' => 'savedSearch',
        'term' => 't',
        'wholeWord' => true,
        'phrase' => false,
        'position' => 2,
    ];

    private const array ENTRY_SHARE = [
        'kind' => 'entryShare',
        'feedUrl' => 'https://example.com/feed.xml',
        'guidHash' => 'hash-1',
        'sharedAt' => '2026-03-04T05:06:07+02:00',
    ];

    public function testItParsesASavedSearchLine(): void
    {
        self::assertEquals(new SavedSearchLine('t', true, false, 2), self::lines()->parseLine(self::SAVED_SEARCH));
    }

    public function testItReadsAnOffsetDateAsUtc(): void
    {
        $line = self::lines()->parseLine(self::ENTRY_SHARE);

        self::assertInstanceOf(EntryShareLine::class, $line);
        self::assertSame('2026-03-04T03:06:07+00:00', $line->sharedAt->format(\DateTimeInterface::ATOM));
        self::assertSame('UTC', $line->sharedAt->getTimezone()->getName());
    }

    public function testItRefusesAStringForAnInteger(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "position" is missing or not an integer.'));

        self::lines()->parseLine(['position' => '2'] + self::SAVED_SEARCH);
    }

    public function testItRefusesANullForABoolean(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "phrase" is missing or not a boolean.'));

        self::lines()->parseLine(['phrase' => null] + self::SAVED_SEARCH);
    }

    public function testItRefusesAnIntegerForAString(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "term" is missing or not a string.'));

        self::lines()->parseLine(['term' => 7] + self::SAVED_SEARCH);
    }

    public function testItRefusesAMissingField(): void
    {
        $line = self::SAVED_SEARCH;
        unset($line['term']);

        $this->expectExceptionObject(new InvalidBackupException('Field "term" is missing.'));

        self::lines()->parseLine($line);
    }

    public function testItRefusesAnEmptyDate(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "sharedAt" is not a valid date.'));

        self::lines()->parseLine(['sharedAt' => ''] + self::ENTRY_SHARE);
    }

    public function testItReadsADateWithoutTimeOrWithFractionalSeconds(): void
    {
        $dateOnly = self::lines()->parseLine(['sharedAt' => '2026-03-04'] + self::ENTRY_SHARE);
        $fractional = self::lines()->parseLine(['sharedAt' => '2026-03-04T05:06:07.123+02:00'] + self::ENTRY_SHARE);

        self::assertInstanceOf(EntryShareLine::class, $dateOnly);
        self::assertInstanceOf(EntryShareLine::class, $fractional);
        self::assertSame('2026-03-04T00:00:00.000+00:00', $dateOnly->sharedAt->format('Y-m-d\\TH:i:s.vP'));
        self::assertSame('2026-03-04T03:06:07.123+00:00', $fractional->sharedAt->format('Y-m-d\\TH:i:s.vP'));
    }

    public function testItRefusesAnUnparseableDate(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "sharedAt" is not a valid date.'));

        self::lines()->parseLine(['sharedAt' => 'not a date'] + self::ENTRY_SHARE);
    }

    public function testItRefusesANumberForADate(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "sharedAt" is missing or not a string.'));

        self::lines()->parseLine(['sharedAt' => 1_700_000_000] + self::ENTRY_SHARE);
    }

    public function testItRefusesAnUnknownKind(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Unknown line kind "bogus".'));

        self::lines()->parseLine(['kind' => 'bogus'] + self::SAVED_SEARCH);
    }

    public function testItRefusesALineWithoutAKind(): void
    {
        $line = self::SAVED_SEARCH;
        unset($line['kind']);

        $this->expectExceptionObject(new InvalidBackupException('Field "kind" is missing or not a string.'));

        self::lines()->parseLine($line);
    }

    public function testItWritesASavedSearchLine(): void
    {
        self::assertSame(
            '{"kind":"savedSearch","term":"climate","wholeWord":true,"phrase":false,"position":4}',
            self::lines()->formatLine(new SavedSearchLine('climate', true, false, 4)),
        );
    }

    public function testItWritesAnEntryShareInstantInUtc(): void
    {
        self::assertSame(
            '{"kind":"entryShare","feedUrl":"https://example.com/feed.xml","guidHash":"hash-1",'
            . '"sharedAt":"2026-03-04T03:06:07+00:00"}',
            self::lines()->formatLine(new EntryShareLine(
                'https://example.com/feed.xml',
                'hash-1',
                new \DateTimeImmutable('2026-03-04T05:06:07+02:00'),
            )),
        );
    }

    public function testItRefusesAnUnknownValueForARequiredEnum(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "theme" is missing or not a valid value.'));

        self::themedLines()->parseLine(['kind' => 'themed', 'theme' => 'neon']);
    }

    public function testItReadsAKnownValueForARequiredEnum(): void
    {
        self::assertEquals(
            new ThemedBackupLine(Theme::Classic),
            self::themedLines()->parseLine(['kind' => 'themed', 'theme' => 'classic']),
        );
    }

    private static function themedLines(): BackupLineSerializer
    {
        $serializer = self::getContainer()->get('serializer');
        self::assertInstanceOf(SerializerInterface::class, $serializer);
        self::assertInstanceOf(NormalizerInterface::class, $serializer);
        self::assertInstanceOf(DenormalizerInterface::class, $serializer);

        return new BackupLineSerializer($serializer, new class () implements ClassDiscriminatorResolverInterface {
            public function getMappingForClass(string $class): ClassDiscriminatorMapping
            {
                return new ClassDiscriminatorMapping('kind', ['themed' => ThemedBackupLine::class]);
            }

            public function getMappingForMappedObject(object|string $object): ?ClassDiscriminatorMapping
            {
                return null;
            }

            public function getTypeForMappedObject(object|string $object): ?string
            {
                return null;
            }
        });
    }
}
