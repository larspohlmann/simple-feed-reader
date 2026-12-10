<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Entity\Label;
use App\Entity\MutedTerm;
use App\Enum\FeedLanguage;
use App\Enum\Handedness;
use App\Enum\InclusionSurface;
use App\Enum\MagazineStyle;
use App\Enum\MutedTermKind;
use App\Enum\ReadingWidth;
use App\Enum\SidebarStyle;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Enum\Theme;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Library\Mute\MutedTermEditor;
use App\Service\Operations\Backup\AccountLineNormalizer;
use App\Service\Operations\Backup\BackupLineSerializer;
use App\Service\Operations\Backup\Dto\BackupLine\AccountLine;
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
use App\Service\Sourcing\FeedDirectory\Model\FeedDirectoryScopeModel;
use App\Tests\Support\FailingDenormalizer;
use App\Tests\Support\SerializesBackupLines;
use App\Tests\Support\ThemedBackupLine;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testItRefusesAnUnknownValueForARequiredEnum(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "theme" is missing or not a valid value.'));

        self::themedLines()->parseLine(['kind' => 'themed', 'theme' => 'neon']);
    }

    public function testATypeErrorOutsideTheLineConstructorIsNotARefusal(): void
    {
        $failing = new \TypeError('strlen(): Argument #1 ($string) must be of type string, array given');
        $this->expectExceptionObject($failing);

        self::themedLinesThrough(new FailingDenormalizer($failing))->parseLine(['kind' => 'themed', 'theme' => 'x']);
    }

    public function testItReadsAKnownValueForARequiredEnum(): void
    {
        self::assertEquals(
            new ThemedBackupLine(Theme::Classic),
            self::themedLines()->parseLine(['kind' => 'themed', 'theme' => 'classic']),
        );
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
        $line = self::lines()->parseLine($fields + [
            'kind' => 'subscription', 'feedUrl' => 'https://one.example/rss', 'customTitle' => null, 'position' => 0,
            'markedReadUntil' => null, 'createdAt' => '2026-07-01T00:00:00+00:00', 'tags' => [],
        ]);
        self::assertInstanceOf(SubscriptionLine::class, $line);

        return $line;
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
        self::assertSame([], self::parseEntryState(['labels' => null])->labels);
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
        self::assertSame([], self::parseEntryState([])->labels);
    }

    public function testAnEntryStateDropsBlankAndOverlongLabelNames(): void
    {
        $state = self::parseEntryState(['labels' => ['  Work  ', '   ', str_repeat('x', Label::NAME_MAX_LENGTH + 1)]]);

        self::assertSame(['Work'], $state->labels);
    }

    public function testANonStringLabelIsRefused(): void
    {
        $this->expectExceptionObject(new InvalidBackupException('Field "labels[1]" is missing or not a string.'));

        self::parseEntryState(['labels' => ['Work', 7]]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function parseEntryState(array $extra): EntryStateLine
    {
        $line = self::lines()->parseLine([
            'kind' => 'entryState', 'feedUrl' => 'https://one.example/rss', 'guidHash' => 'hash',
            'isHidden' => false, 'isFavorite' => true, 'isKept' => false, 'hiddenAt' => null,
            'isViewed' => false, 'viewedAt' => null, 'likedAt' => null,
            ...$extra,
        ]);
        self::assertInstanceOf(EntryStateLine::class, $line);

        return $line;
    }

    /** @return array<string, mixed> */
    private static function feedLine(string $url, string $sourceFormat): array
    {
        return [
            'kind' => 'feed', 'url' => $url, 'siteUrl' => null, 'title' => 'Feed', 'description' => null,
            'faviconUrl' => null, 'imageUrl' => null, 'sourceFormat' => $sourceFormat,
        ];
    }

    public function testAnOlderBackupSharesEverything(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertTrue($line->sharingEnabled);
        self::assertSame([], $line->hiddenShareTargets);
    }

    public function testAnOlderBackupShowsTrending(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertTrue($line->reading->trendingEnabled);
    }

    public function testItReadsTrending(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'trendingEnabled' => false]);

        self::assertFalse($line->reading->trendingEnabled);
    }

    public function testAnOlderBackupAsksBeforeMarkingRead(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertTrue($line->reading->confirmMarkRead);
    }

    public function testItReadsTheMarkReadConfirmation(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'confirmMarkRead' => false]);

        self::assertFalse($line->reading->confirmMarkRead);
    }

    public function testAnOlderBackupHasNoFeedDirectoryScope(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertEquals(new FeedDirectoryScopeModel([], []), $line->feedDirectoryScope);
    }

    public function testItReadsTheFeedDirectoryScope(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'feedDirectoryScope' => ['countries' => ['DE', 'AT'], 'languages' => ['de']],
        ]);

        self::assertSame(['DE', 'AT'], $line->feedDirectoryScope->countries);
        self::assertSame(['de'], $line->feedDirectoryScope->languages);
    }

    public function testAHalfScopeRestoresAsNoScope(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'feedDirectoryScope' => ['countries' => ['DE'], 'languages' => []],
        ]);

        self::assertEquals(new FeedDirectoryScopeModel([], []), $line->feedDirectoryScope);
    }

    public function testItReadsSharing(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'sharingEnabled' => false,
            'hiddenShareTargets' => ['facebook', 'x'],
        ]);

        self::assertFalse($line->sharingEnabled);
        self::assertSame(['facebook', 'x'], $line->hiddenShareTargets);
    }

    public function testAnOlderBackupRemembersShares(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertTrue($line->rememberShares);
    }

    public function testItReadsTheRememberSharesSetting(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'rememberShares' => false,
        ]);

        self::assertFalse($line->rememberShares);
    }

    public function testItReadsTheMagazineStyle(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'magazineStyle' => 'airy',
        ]);

        self::assertSame(MagazineStyle::Airy, $line->reading->magazineStyle);
    }

    public function testAMissingMagazineStyleFallsBackToBoxed(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame(MagazineStyle::Boxed, $line->reading->magazineStyle);
    }

    public function testAnInvalidMagazineStyleFallsBackToBoxed(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'magazineStyle' => 'sideways',
        ]);

        self::assertSame(MagazineStyle::Boxed, $line->reading->magazineStyle);
    }

    public function testItReadsTheSidebarStyle(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'sidebarStyle' => 'airy',
        ]);

        self::assertSame(SidebarStyle::Airy, $line->reading->sidebarStyle);
    }

    public function testAMissingSidebarStyleFallsBackToBoxed(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame(SidebarStyle::Boxed, $line->reading->sidebarStyle);
    }

    public function testAnInvalidSidebarStyleFallsBackToBoxed(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'sidebarStyle' => 'sideways',
        ]);

        self::assertSame(SidebarStyle::Boxed, $line->reading->sidebarStyle);
    }

    public function testANonStringSidebarStyleIsRefused(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Field "sidebarStyle" is missing or not a string.');

        self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'sidebarStyle' => 5]);
    }

    public function testItReadsTheTheme(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'theme' => 'classic',
        ]);

        self::assertSame(Theme::Classic, $line->reading->theme);
    }

    public function testAMissingThemeFallsBackToGraphite(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame(Theme::Graphite, $line->reading->theme);
    }

    public function testAnInvalidThemeFallsBackToGraphite(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'theme' => 'sepia',
        ]);

        self::assertSame(Theme::Graphite, $line->reading->theme);
    }

    public function testANonStringThemeIsRefused(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Field "theme" is missing or not a string.');

        self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'theme' => 5]);
    }

    public function testItReadsTheHandedness(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'handedness' => 'left',
        ]);

        self::assertSame(Handedness::Left, $line->reading->handedness);
    }

    public function testAMissingHandednessFallsBackToRight(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame(Handedness::Right, $line->reading->handedness);
    }

    public function testAnInvalidHandednessFallsBackToRight(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'handedness' => 'both',
        ]);

        self::assertSame(Handedness::Right, $line->reading->handedness);
    }

    public function testItReadsTheReadingWidth(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'readingWidth' => 'wide',
        ]);

        self::assertSame(ReadingWidth::Wide, $line->reading->readingWidth);
    }

    public function testAMissingReadingWidthFallsBackToStandard(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame(ReadingWidth::Standard, $line->reading->readingWidth);
    }

    public function testAnUnknownReadingWidthFallsBackToStandard(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'readingWidth' => 'huge',
        ]);

        self::assertSame(ReadingWidth::Standard, $line->reading->readingWidth);
    }

    /** An older backup's `recommendationSettings` object is ignored, not rejected: the format does not carry it. */
    public function testALegacyRecommendationSettingsBlockIsIgnored(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => false,
            'magazineStyle' => 'airy',
            'recommendationSettings' => ['guidancePrompt' => 'Only long reads.', 'batchCount' => 3],
        ]);

        self::assertSame('de', $line->locale);
        self::assertFalse($line->reading->scrapeFallbackEnabled);
        self::assertSame(MagazineStyle::Airy, $line->reading->magazineStyle);
    }

    public function testANetworkListedTwiceIsIncludedOnce(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'savedSearchIncludedNetworks' => ['bluesky', 'bluesky', 'mastodon'],
        ]);

        self::assertSame(
            [SocialNetwork::Bluesky, SocialNetwork::Mastodon],
            $line->networks->savedSearchIncludedNetworks,
        );
    }

    public function testARestoreKeepsLemmy(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'savedSearchIncludedNetworks' => ['bluesky', 'lemmy', 'myspace'],
        ]);

        self::assertSame([SocialNetwork::Bluesky, SocialNetwork::Lemmy], $line->networks->savedSearchIncludedNetworks);
    }

    public function testAForYouExcludedNetworkListedTwiceIsExcludedOnce(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'forYouExcludedNetworks' => ['mastodon', 'mastodon', 'bluesky'],
        ]);

        self::assertSame(
            [SocialNetwork::Mastodon, SocialNetwork::Bluesky],
            $line->networks->excludedFrom(InclusionSurface::ForYou),
        );
    }

    public function testAnAllItemsExcludedNetworkListedTwiceIsExcludedOnce(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'allItemsExcludedNetworks' => ['bluesky', 'bluesky', 'mastodon'],
        ]);

        self::assertSame(
            [SocialNetwork::Bluesky, SocialNetwork::Mastodon],
            $line->networks->excludedFrom(InclusionSurface::AllItems),
        );
    }

    public function testALineWithoutAllItemsExclusionsExcludesNoNetwork(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame([], $line->networks->excludedFrom(InclusionSurface::AllItems));
    }

    public function testATrendingExcludedNetworkListedTwiceIsExcludedOnce(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'trendingExcludedNetworks' => ['mastodon', 'mastodon'],
        ]);

        self::assertSame([SocialNetwork::Mastodon], $line->networks->excludedFrom(InclusionSurface::Trending));
    }

    public function testALineWithoutTrendingExclusionsExcludesNoNetwork(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame([], $line->networks->excludedFrom(InclusionSurface::Trending));
    }

    public function testAnOlderAccountLineExcludesFromYourStreamWhatForYouExcluded(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'forYouExcludedNetworks' => ['bluesky'],
        ]);

        self::assertSame([SocialNetwork::Bluesky], $line->networks->excludedFrom(InclusionSurface::YourStream));
    }

    public function testAYourStreamExclusionRoundTripsOnItsOwn(): void
    {
        $encoded = self::lines()->formatLine(self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'forYouExcludedNetworks' => [],
            'yourStreamExcludedNetworks' => ['mastodon'],
        ]));
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($encoded, true, flags: \JSON_THROW_ON_ERROR);
        $line = self::parseAccount($decoded);

        self::assertSame(['mastodon'], $decoded['yourStreamExcludedNetworks']);
        self::assertSame([], $decoded['forYouExcludedNetworks']);
        self::assertSame([SocialNetwork::Mastodon], $line->networks->excludedFrom(InclusionSurface::YourStream));
        self::assertSame([], $line->networks->excludedFrom(InclusionSurface::ForYou));
    }

    public function testANonStringMagazineStyleIsRefused(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Field "magazineStyle" is missing or not a string.');

        self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'magazineStyle' => 5]);
    }

    public function testMutedTermsDropWhatCouldNotBeSaved(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [
                ['kind' => 'words', 'term' => '(g+)'],
                ['kind' => 'phrase', 'term' => 'unknown kind'],
                ['kind' => 'words', 'term' => '   '],
                ['kind' => 'words', 'term' => str_repeat('x', MutedTerm::TERM_MAX_LENGTH + 1)],
                ['kind' => 'words', 'term' => "tab\tinside"],
                ['kind' => 'words', 'term' => '(G+)'],
                ['kind' => 'words', 'term' => '*'],
                ['kind' => 'title', 'term' => 'a?'],
                ['kind' => 'account', 'term' => '(g+)'],
                ['kind' => 'words'],
                ['kind' => 5, 'term' => 'not a kind'],
                'not an object',
                ['kind' => 'words', 'term' => ' ' . str_repeat('y', MutedTerm::TERM_MAX_LENGTH) . ' '],
            ],
        ]);

        self::assertEquals([
            new MutedTermDefinitionModel(MutedTermKind::Words, '(g+)'),
            new MutedTermDefinitionModel(MutedTermKind::Account, '(g+)'),
            new MutedTermDefinitionModel(MutedTermKind::Words, ' ' . str_repeat('y', MutedTerm::TERM_MAX_LENGTH) . ' '),
        ], $line->mutedTerms);
    }

    public function testAnAccountTermWithALeadingAtIsADuplicateOfTheBareOne(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [
                ['kind' => 'account', 'term' => '@Alice@mastodon.social'],
                ['kind' => 'account', 'term' => 'alice@mastodon.social'],
            ],
        ]);

        self::assertEquals(
            [new MutedTermDefinitionModel(MutedTermKind::Account, '@Alice@mastodon.social')],
            $line->mutedTerms,
        );
    }

    public function testOnlyTheFirstHundredMutedTermsAreKept(): void
    {
        $terms = array_map(
            static fn (int $index): array => ['kind' => 'words', 'term' => 'term ' . $index],
            range(1, MutedTermEditor::TERMS_PER_USER + 1),
        );

        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'mutedTerms' => $terms]);

        self::assertCount(MutedTermEditor::TERMS_PER_USER, $line->mutedTerms);
        self::assertSame('term ' . MutedTermEditor::TERMS_PER_USER, array_last($line->mutedTerms)?->term);
    }

    public function testAFileWithoutMutedTermsRestoresNone(): void
    {
        self::assertSame([], self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true])->mutedTerms);
        self::assertSame([], self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => 'not a list',
        ])->mutedTerms);
    }

    public function testMutedTermsRoundTripAsKindAndTerm(): void
    {
        $encoded = self::lines()->formatLine(self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [
                ['kind' => 'words', 'term' => '(g+)'],
                ['kind' => 'account', 'term' => '@name@host'],
                ['kind' => 'title', 'term' => '(g+)'],
            ],
        ]));

        self::assertStringEndsWith(
            ',"mutedTerms":[{"kind":"words","term":"(g+)"},{"kind":"account","term":"@name@host"},'
            . '{"kind":"title","term":"(g+)"}]}',
            $encoded,
        );
    }

    public function testTheAccountNormalizerNormalizesNothingButAnAccountLine(): void
    {
        $this->expectException(\LogicException::class);

        new AccountLineNormalizer()->normalize(new \stdClass());
    }

    public function testTheAccountNormalizerDenormalizesNothingButAnArray(): void
    {
        $this->expectException(\LogicException::class);

        new AccountLineNormalizer()->denormalize('account', AccountLine::class);
    }

    public function testAnAccountLineReachesItsNormalizer(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [
                ['kind' => 'words', 'term' => 'spoiler'],
                ['kind' => 'words', 'term' => 'spoiler'],
            ],
        ]);

        self::assertEquals([new MutedTermDefinitionModel(MutedTermKind::Words, 'spoiler')], $line->mutedTerms);
    }

    /** @param array<string, mixed> $fields */
    private static function parseAccount(array $fields): AccountLine
    {
        $line = self::lines()->parseLine(['kind' => 'account'] + $fields);
        self::assertInstanceOf(AccountLine::class, $line);

        return $line;
    }

    private static function themedLines(): BackupLineSerializer
    {
        $serializer = self::getContainer()->get('serializer');
        self::assertInstanceOf(SerializerInterface::class, $serializer);
        self::assertInstanceOf(NormalizerInterface::class, $serializer);
        self::assertInstanceOf(DenormalizerInterface::class, $serializer);

        return self::themedLinesThrough($serializer);
    }

    private static function themedLinesThrough(
        SerializerInterface&NormalizerInterface&DenormalizerInterface $serializer,
    ): BackupLineSerializer {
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
