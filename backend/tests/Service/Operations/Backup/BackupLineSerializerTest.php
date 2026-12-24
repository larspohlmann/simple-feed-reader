<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Entity\Label;
use App\Enum\FeedLanguage;
use App\Enum\InclusionSurface;
use App\Enum\SourceFormat;
use App\Service\Operations\Backup\BackupLineSerializer;
use App\Service\Operations\Backup\Dto\BackupLine\BackedUpLabel;
use App\Service\Operations\Backup\Dto\BackupLine\BackupHeader;
use App\Service\Operations\Backup\Dto\BackupLine\BackupTotals;
use App\Service\Operations\Backup\Dto\BackupLine\EntryShareLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Dto\BackupLine\FeedLine;
use App\Service\Operations\Backup\Dto\BackupLine\FooterLine;
use App\Service\Operations\Backup\Dto\BackupLine\LabelLine;
use App\Service\Operations\Backup\Dto\BackupLine\SavedSearchLine;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionLine;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionTagReference;
use App\Service\Operations\Backup\Dto\BackupLine\TagLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Model\BackupProvenanceModel;
use App\Tests\Support\FixedLineKinds;
use App\Tests\Support\SerializesBackupLines;
use App\Tests\Support\StubSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorMapping;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;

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

    private const array FOUNDATION_HEADER = [
        'kind' => 'header',
        'schemaVersion' => 3,
        'createdAt' => '2026-03-04T05:06:07+02:00',
        'sourceUrl' => null,
        'sourceEmail' => null,
        'backupId' => 'backup-1',
        'part' => 0,
        'parts' => 3,
        'totals' => ['entries' => 10, 'entryStates' => 4],
    ];

    public function testItParsesAFoundationHeaderWithTotals(): void
    {
        $header = self::lines()->parseLine(self::FOUNDATION_HEADER);

        self::assertInstanceOf(BackupHeader::class, $header);
        self::assertEquals(new BackupTotals(10, 4), $header->totals);
        self::assertSame(3, $header->parts);
    }

    public function testItParsesAnEntryPartHeaderWithoutTotals(): void
    {
        $header = self::lines()->parseLine(['part' => 2, 'parts' => null, 'totals' => null] + self::FOUNDATION_HEADER);

        self::assertInstanceOf(BackupHeader::class, $header);
        self::assertNull($header->parts);
        self::assertNull($header->totals);
    }

    public function testItParsesAHeaderWhosePartsAndTotalsAreAbsent(): void
    {
        $line = self::FOUNDATION_HEADER;
        unset($line['parts'], $line['totals']);

        $header = self::lines()->parseLine($line);

        self::assertInstanceOf(BackupHeader::class, $header);
        self::assertNull($header->parts);
        self::assertNull($header->totals);
    }

    public function testItRefusesATotalsEntryThatIsNotAnInteger(): void
    {
        $this->expectExceptionObject(new InvalidBackupException(
            'Field "totals.entries" is missing or not an integer.',
        ));

        self::lines()->parseLine(['totals' => ['entries' => '10', 'entryStates' => 4]] + self::FOUNDATION_HEADER);
    }

    public function testItParsesAFooter(): void
    {
        self::assertEquals(
            new FooterLine(['tag' => 3]),
            self::lines()->parseLine(['kind' => 'footer', 'counts' => ['tag' => 3]]),
        );
    }

    public function testItRefusesANonIntegerFooterCount(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "counts[tag]" is missing or not an integer.'));

        self::lines()->parseLine(['kind' => 'footer', 'counts' => ['tag' => '3']]);
    }

    /** @param array<mixed, mixed> $counts */
    #[DataProvider('countsWithNonStringKeys')]
    public function testItRefusesFooterCountsWithANonStringKey(array $counts): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "counts" contains a non-integer entry.'));

        self::lines()->parseLine(['kind' => 'footer', 'counts' => $counts]);
    }

    /** @return iterable<string, array{array<mixed, mixed>}> */
    public static function countsWithNonStringKeys(): iterable
    {
        yield 'a list' => [[1, 2]];
        yield 'a numeric key' => [['1' => 5]];
    }

    public function testItRefusesAFooterWithoutCounts(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "counts" is missing.'));

        self::lines()->parseLine(['kind' => 'footer']);
    }

    public function testItDoesNotWriteIsFoundation(): void
    {
        $line = self::lines()->formatLine(BackupHeader::entryPart(
            new BackupProvenanceModel(
                'backup-1',
                new \DateTimeImmutable('2026-03-04T05:06:07Z'),
                null,
                'me@example.com',
            ),
            1,
        ));

        self::assertStringNotContainsString('oundation', $line);
    }

    public function testItWritesAHeaderWithItsTotalsNested(): void
    {
        self::assertSame(
            '{"kind":"header","schemaVersion":3,"createdAt":"2026-03-04T03:06:07+00:00","sourceUrl":null,'
            . '"sourceEmail":null,"backupId":"backup-1","part":0,"parts":3,'
            . '"totals":{"entries":10,"entryStates":4}}',
            self::lines()->formatLine(new BackupHeader(
                3,
                new \DateTimeImmutable('2026-03-04T05:06:07+02:00'),
                null,
                null,
                'backup-1',
                0,
                3,
                new BackupTotals(10, 4),
            )),
        );
    }

    public function testALineThatDenormalizesToAnotherObjectIsALogicError(): void
    {
        $this->expectExceptionObject(new \LogicException(
            LabelLine::class . ' did not denormalize to a backup line.',
        ));

        self::labelLinesThrough(new StubSerializer(new \stdClass()))->parseLine(['kind' => 'label']);
    }

    public function testALineOfAnotherKindThanRequiredIsALogicError(): void
    {
        $this->expectExceptionObject(new \LogicException(
            sprintf('%s did not parse to a %s.', LabelLine::class, BackupHeader::class),
        ));

        self::lines()->requireLine(BackupHeader::class, ['kind' => 'label', 'name' => 'Work', 'position' => 0]);
    }

    #[DataProvider('normalizationsThatAreNoObject')]
    public function testALineThatNormalizesToNoObjectIsALogicError(mixed $normalized): void
    {
        $this->expectExceptionObject(new \LogicException('A backup line did not normalize to an object.'));

        self::labelLinesThrough(new StubSerializer($normalized))->formatLine(new LabelLine('Work', 0, null, null));
    }

    /** @return iterable<string, array{mixed}> */
    public static function normalizationsThatAreNoObject(): iterable
    {
        yield 'a string' => ['label'];
        yield 'a list' => [['label']];
    }

    public function testAKindThatComesLaterInTheNormalizationIsWrittenFirst(): void
    {
        $lines = self::labelLinesThrough(new StubSerializer(['name' => 'Work', 'kind' => 'label']));

        self::assertSame(
            '{"kind":"label","name":"Work"}',
            $lines->formatLine(new LabelLine('Work', 0, null, null)),
        );
    }

    public function testANormalizationWithoutAKindIsWrittenAsItIs(): void
    {
        $lines = self::labelLinesThrough(new StubSerializer(['name' => 'Work']));

        self::assertSame('{"name":"Work"}', $lines->formatLine(new LabelLine('Work', 0, null, null)));
    }

    public function testNoKindIsKnownWhenTheResolverHasNoMappingForLines(): void
    {
        $lines = new BackupLineSerializer(new StubSerializer(null), self::resolverWithMapping(null));

        $this->expectExceptionObject(new InvalidBackupException('Unknown line kind "label".'));

        $lines->parseLine(['kind' => 'label']);
    }

    public function testAMappedClassThatIsNoBackupLineIsNoKnownKind(): void
    {
        $lines = new BackupLineSerializer(
            new StubSerializer(null),
            self::resolverWithMapping(new ClassDiscriminatorMapping('kind', ['stray' => \stdClass::class])),
        );

        $this->expectExceptionObject(new InvalidBackupException('Unknown line kind "stray".'));

        $lines->parseLine(['kind' => 'stray']);
    }

    public function testAMappingKeyThatIsNoStringIsNoKnownKind(): void
    {
        $listMapping = new class ('kind', []) extends ClassDiscriminatorMapping {
            /** @return array<int, class-string<LabelLine>> */
            #[\Override]
            public function getTypesMapping(): array
            {
                return [LabelLine::class];
            }
        };
        $lines = new BackupLineSerializer(new StubSerializer(null), self::resolverWithMapping($listMapping));

        $this->expectExceptionObject(new InvalidBackupException('Unknown line kind "0".'));

        $lines->parseLine(['kind' => '0']);
    }

    public function testAnOldTagLineSeedsYourStreamFromForYou(): void
    {
        $line = self::lines()->parseLine([
            'kind' => 'tag', 'name' => 'Noise', 'color' => null, 'icon' => null, 'position' => 0,
            'includeInForYou' => false,
        ]);

        self::assertInstanceOf(TagLine::class, $line);
        self::assertFalse($line->inclusions->isIncludedIn(InclusionSurface::YourStream));
    }

    public function testAnOldSubscriptionLineIncludesEverywhere(): void
    {
        $line = self::lines()->parseLine([
            'kind' => 'subscription', 'feedUrl' => 'https://one.example/rss', 'customTitle' => null, 'position' => 0,
            'markedReadUntil' => null, 'createdAt' => '2026-07-01T00:00:00+00:00', 'tags' => [],
        ]);

        self::assertInstanceOf(SubscriptionLine::class, $line);
        foreach (InclusionSurface::cases() as $surface) {
            self::assertTrue($line->inclusions->isIncludedIn($surface), $surface->name);
        }
    }

    public function testItRefusesATagReferenceWithAStringPosition(): void
    {
        $this->expectExceptionObject(
            new InvalidBackupException('Field "tags[0].position" is missing or not an integer.'),
        );

        self::lines()->parseLine([
            'kind' => 'subscription', 'feedUrl' => 'https://one.example/rss', 'customTitle' => null, 'position' => 0,
            'markedReadUntil' => null, 'createdAt' => '2026-07-01T00:00:00+00:00',
            'tags' => [['name' => 'a', 'position' => '1']],
        ]);
    }

    public function testItReadsTagReferencesKeyedByName(): void
    {
        $line = self::parseSubscription(['tags' => ['a' => ['name' => 'x', 'position' => 1]]]);

        self::assertEquals([new SubscriptionTagReference('x', 1)], $line->tags);
    }

    public function testItReadsTagReferencesKeyedByNumberAsAList(): void
    {
        $line = self::parseSubscription(['tags' => ['2' => ['name' => 'x', 'position' => 1]]]);

        self::assertEquals([new SubscriptionTagReference('x', 1)], $line->tags);
    }

    public function testItRefusesTagsThatAreNotAList(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "tags" is missing or not an array.'));

        self::parseSubscription(['tags' => 'abc']);
    }

    public function testItRefusesTotalsThatAreNotAnObject(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "totals" is missing or not an object.'));

        self::lines()->parseLine(['totals' => 'x'] + self::FOUNDATION_HEADER);
    }

    /** @param array<string, mixed> $fields */
    private static function parseSubscription(array $fields): SubscriptionLine
    {
        return self::lines()->requireLine(SubscriptionLine::class, $fields + [
            'kind' => 'subscription', 'feedUrl' => 'https://one.example/rss', 'customTitle' => null, 'position' => 0,
            'markedReadUntil' => null, 'createdAt' => '2026-07-01T00:00:00+00:00', 'tags' => [],
        ]);
    }

    public function testItIgnoresACraftedInclusionsKey(): void
    {
        $line = self::lines()->parseLine([
            'kind' => 'tag', 'name' => 'Noise', 'color' => null, 'icon' => null, 'position' => 0,
            'inclusions' => ['allItems' => false],
        ]);

        self::assertInstanceOf(TagLine::class, $line);
        foreach (InclusionSurface::cases() as $surface) {
            self::assertTrue($line->inclusions->isIncludedIn($surface), $surface->name);
        }
    }

    public function testItRefusesANonBooleanSwitchNamingTheWireKey(): void
    {
        $this->expectExceptionObject(
            new InvalidBackupException('Field "includeInForYou" is missing or not a boolean.'),
        );

        self::lines()->parseLine([
            'kind' => 'tag', 'name' => 'Noise', 'color' => null, 'icon' => null, 'position' => 0,
            'includeInForYou' => 'no',
        ]);
    }

    public function testAFeedIsReadInTheLanguageItsLineNames(): void
    {
        $line = self::lines()->parseLine(['language' => 'fr'] + self::feedLine('https://example.com/rss', 'xml'));

        self::assertInstanceOf(FeedLine::class, $line);
        self::assertSame(FeedLanguage::French, $line->language);
    }

    public function testAnUnknownFeedLanguageReadsAsNull(): void
    {
        $line = self::lines()->parseLine(['language' => 'xx'] + self::feedLine('https://example.com/rss', 'rss'));

        self::assertInstanceOf(FeedLine::class, $line);
        self::assertNull($line->language);
    }

    #[DataProvider('nonStringLanguages')]
    public function testANonStringLanguageOnALanguageCarryingFormatIsRefused(mixed $language): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "language" is not a string.'));

        self::lines()->parseLine(['language' => $language] + self::feedLine('https://example.com/rss', 'rss'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function nonStringLanguages(): iterable
    {
        yield 'an integer' => [5];
        yield 'a list' => [['x']];
        yield 'a boolean' => [true];
        yield 'a float' => [1.5];
    }

    public function testAnEmptyLanguageStringOnALanguageCarryingFormatReadsAsNull(): void
    {
        $line = self::lines()->parseLine(['language' => ''] + self::feedLine('https://example.com/rss', 'rss'));

        self::assertInstanceOf(FeedLine::class, $line);
        self::assertNull($line->language);
    }

    #[DataProvider('nonStringLanguages')]
    public function testAnyLanguageOnAFormatThatCarriesNoneReadsAsNull(mixed $language): void
    {
        $line = self::lines()->parseLine(['language' => $language] + self::feedLine('saved:4', SourceFormat::SAVED));

        self::assertInstanceOf(FeedLine::class, $line);
        self::assertNull($line->language);
    }

    public function testANonStringNullableFieldNamesTheStringType(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "title" is missing or not a string.'));

        self::lines()->parseLine(['title' => 5] + self::feedLine('https://example.com/rss', 'rss'));
    }

    public function testAnEntryStateWithNullLabelsReadsEmpty(): void
    {
        self::assertSame([], self::parseEntryState(['labels' => null, 'datedLabels' => null])->datedLabels);
    }

    public function testAFeedLineWithoutALanguageReadsNone(): void
    {
        $line = self::lines()->parseLine(self::feedLine('https://example.com/rss', 'xml'));

        self::assertInstanceOf(FeedLine::class, $line);
        self::assertNull($line->language);
    }

    public function testALanguageOnAFormatThatCarriesNoneIsDropped(): void
    {
        $line = self::lines()->parseLine(['language' => 'fr'] + self::feedLine('saved:4', SourceFormat::SAVED));

        self::assertInstanceOf(FeedLine::class, $line);
        self::assertNull($line->language);
    }

    /** @param array<string, mixed> $decoded */
    #[DataProvider('privateFeedLines')]
    public function testAPrivateSocialFeedIsRefused(array $decoded): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('private social feed');

        self::lines()->parseLine($decoded);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function privateFeedLines(): iterable
    {
        yield 'a social url, posing as rss' => [self::feedLine('social:bluesky:5:home', SourceFormat::XML)];
        yield 'a social format' => [self::feedLine('https://example.com/feed.xml', SourceFormat::MASTODON_API)];
    }

    /** @param array<string, mixed> $decoded */
    #[DataProvider('mixedSavedFeedLines')]
    public function testAMixedSavedFeedIsRefused(array $decoded): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('mixes a saved-feed address and format');

        self::lines()->parseLine($decoded);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function mixedSavedFeedLines(): iterable
    {
        yield 'a saved format on a shared address' => [
            self::feedLine('https://shared.example/feed.xml', SourceFormat::SAVED),
        ];
        yield 'a saved address with a fetched format' => [self::feedLine('saved:4', SourceFormat::XML)];
    }

    public function testASavedFeedIsRead(): void
    {
        $line = self::lines()->parseLine(self::feedLine('saved:4', SourceFormat::SAVED));

        self::assertInstanceOf(FeedLine::class, $line);
        self::assertSame('saved:4', $line->url);
    }

    public function testALabelNameIsTrimmed(): void
    {
        $line = self::lines()->parseLine(['kind' => 'label', 'name' => ' Work ', 'position' => 0]);

        self::assertInstanceOf(LabelLine::class, $line);
        self::assertSame('Work', $line->name);
    }

    #[DataProvider('namesNoLabelHolds')]
    public function testABlankLabelNameIsRefused(string $name): void
    {
        $this->expectExceptionObject(
            new InvalidBackupException('Field "name" of a label must hold 1 to 60 characters.'),
        );

        self::lines()->parseLine(['kind' => 'label', 'name' => $name, 'position' => 0]);
    }

    /** @return iterable<string, array{string}> */
    public static function namesNoLabelHolds(): iterable
    {
        yield 'an empty name' => [''];
        yield 'a name of only whitespace' => ["  \t "];
        yield 'a name one character too long' => [str_repeat('a', Label::NAME_MAX_LENGTH + 1)];
    }

    public function testAnEntryStateWithoutLabelsReadsEmpty(): void
    {
        self::assertSame([], self::parseEntryState([])->datedLabels);
    }

    public function testAnEntryStateDropsBlankAndOverlongLabelNames(): void
    {
        $state = self::parseEntryState(['labels' => ['  Work  ', '   ', str_repeat('x', Label::NAME_MAX_LENGTH + 1)]]);

        self::assertEquals([new BackedUpLabel('Work', null)], $state->datedLabels);
    }

    public function testANonStringLabelIsRefused(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "labels[1]" is missing or not a string.'));

        self::parseEntryState(['labels' => ['Work', 7]]);
    }

    public function testALegacyLabelListThatIsNoListIsRefused(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "labels" is missing or not an array.'));

        self::parseEntryState(['labels' => 'Work']);
    }

    public function testADatedLabelWithAnUnreadableDateIsRefused(): void
    {
        $this->expectExceptionObject(new InvalidBackupException(
            'Field "datedLabels[0].labeledAt" is not a valid date.',
        ));

        self::parseEntryState(['datedLabels' => [['name' => 'Work', 'labeledAt' => 'soon']]]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function parseEntryState(array $extra): EntryStateLine
    {
        return self::lines()->requireLine(EntryStateLine::class, [
            'kind' => 'entryState', 'feedUrl' => 'https://one.example/rss', 'guidHash' => 'hash',
            'isHidden' => false, 'isFavorite' => true, 'isKept' => false, 'hiddenAt' => null,
            'isViewed' => false, 'viewedAt' => null, 'likedAt' => null,
            ...$extra,
        ]);
    }

    /** @return array<string, mixed> */
    private static function feedLine(string $url, string $sourceFormat): array
    {
        return [
            'kind' => 'feed', 'url' => $url, 'siteUrl' => null, 'title' => 'Feed', 'description' => null,
            'faviconUrl' => null, 'imageUrl' => null, 'sourceFormat' => $sourceFormat,
        ];
    }

    private static function resolverWithMapping(
        ?ClassDiscriminatorMapping $mapping,
    ): ClassDiscriminatorResolverInterface {
        return new readonly class ($mapping) implements ClassDiscriminatorResolverInterface {
            public function __construct(private ?ClassDiscriminatorMapping $mapping)
            {
            }

            public function getMappingForClass(string $class): ?ClassDiscriminatorMapping
            {
                return $this->mapping;
            }

            public function getMappingForMappedObject(object|string $object): ?ClassDiscriminatorMapping
            {
                return null;
            }

            public function getTypeForMappedObject(object|string $object): ?string
            {
                return null;
            }
        };
    }

    private static function labelLinesThrough(StubSerializer $serializer): BackupLineSerializer
    {
        return new BackupLineSerializer($serializer, new FixedLineKinds(['label' => LabelLine::class]));
    }
}
