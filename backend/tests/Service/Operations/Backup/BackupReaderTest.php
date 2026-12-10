<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Enum\InclusionSurface;
use App\Enum\MagazineStyle;
use App\Service\Operations\Backup\BackupReader;
use App\Service\Operations\Backup\Dto\BackupLine\AccountLine;
use App\Service\Operations\Backup\Dto\BackupLine\BackupHeader;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Dto\BackupLine\FeedLine;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionLine;
use App\Service\Operations\Backup\Dto\BackupLine\TagLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Tests\Support\SerializesBackupLines;
use App\Tests\Support\ThemedBackupLine;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BackupReaderTest extends KernelTestCase
{
    use SerializesBackupLines;

    /** The production ceiling is 64 MiB; a fixture that size costs hundreds of
     *  MB per test and ran Infection's single-process initial run out of memory (#1083). */
    private const int SMALL_CEILING = 8_192;

    private static function reader(): BackupReader
    {
        return new BackupReader(self::lines());
    }

    /** @param list<array<string, mixed>> $lines */
    private static function gzipOf(array $lines): string
    {
        $ndjson = implode("\n", array_map(
            static fn (array $line): string => json_encode($line, \JSON_THROW_ON_ERROR),
            $lines,
        )) . "\n";

        return (string) gzencode($ndjson);
    }

    /** @return array<string, mixed> */
    private static function header(int $part = 0, int $schemaVersion = 3): array
    {
        return [
            'kind' => 'header',
            'schemaVersion' => $schemaVersion,
            'createdAt' => '2026-08-17T09:00:00+00:00',
            'sourceUrl' => 'https://source.example',
            'sourceEmail' => 'source@example.com',
            'backupId' => 'b4c1d2e3f4a5b6c7',
            'part' => $part,
            'parts' => 0 === $part ? 2 : null,
            'totals' => 0 === $part ? ['entries' => 1, 'entryStates' => 1] : null,
        ];
    }

    /**
     * A header carrying only the version-2 fields — no backupId/part/parts/
     * totals — so a version check must fire on realistic input, not on the
     * missing version-3 fields a version-3-shaped header would pass.
     *
     * @return array<string, mixed>
     */
    private static function bareHeader(int $schemaVersion): array
    {
        return [
            'kind' => 'header',
            'schemaVersion' => $schemaVersion,
            'createdAt' => '2026-08-17T09:00:00+00:00',
            'sourceUrl' => 'https://source.example',
            'sourceEmail' => 'source@example.com',
        ];
    }

    /** @return array<string, mixed> */
    private static function account(): array
    {
        return [
            'kind' => 'account',
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
        ];
    }

    /** @return array<string, mixed> */
    private static function feed(): array
    {
        return [
            'kind' => 'feed', 'url' => 'https://f.example/feed.xml', 'siteUrl' => null, 'title' => 'F',
            'description' => null, 'faviconUrl' => null, 'sourceFormat' => 'xml',
        ];
    }

    /** @return array<string, mixed> */
    private static function entry(): array
    {
        return [
            'kind' => 'entry', 'feedUrl' => 'https://f.example/feed.xml', 'guid' => 'g1',
            'guidHash' => hash('sha256', 'g1'), 'url' => null, 'title' => 'One', 'author' => null,
            'summary' => null, 'contentHtml' => '<p>x</p>', 'imageUrl' => null, 'imageWidth' => null,
            'imageHeight' => null, 'publishedAt' => null, 'createdAt' => '2026-08-01T00:00:00+00:00',
            'effectiveDate' => '2026-08-01T00:00:00+00:00',
        ];
    }

    /** @return array<string, mixed> */
    private static function entryState(): array
    {
        return [
            'kind' => 'entryState', 'feedUrl' => 'https://f.example/feed.xml',
            'guidHash' => hash('sha256', 'g1'), 'isHidden' => true, 'isFavorite' => false,
            'isKept' => false, 'hiddenAt' => '2026-08-02T00:00:00+00:00', 'isViewed' => false,
            'viewedAt' => null,
        ];
    }

    /**
     * @param array<string, int> $counts
     *
     * @return array<string, mixed>
     */
    private static function footer(array $counts = []): array
    {
        return ['kind' => 'footer', 'counts' => $counts + [
            'tag' => 0, 'feed' => 0, 'subscription' => 0, 'entry' => 0, 'entryState' => 0,
        ]];
    }

    public function testAHeaderKindMappedToAnotherLineIsALogicError(): void
    {
        $reader = new BackupReader(self::linesWithKinds(['header' => ThemedBackupLine::class]));
        $this->expectExceptionObject(new \LogicException('A header line did not parse to a header.'));

        iterator_to_array($reader->read(self::gzipOf([self::header() + ['theme' => 'classic']])), false);
    }

    public function testAFooterKindMappedToAnotherLineIsALogicError(): void
    {
        $reader = new BackupReader(self::linesWithKinds([
            'header' => BackupHeader::class,
            'account' => AccountLine::class,
            'footer' => ThemedBackupLine::class,
        ]));
        $this->expectExceptionObject(new \LogicException('A footer line did not parse to a footer.'));

        iterator_to_array($reader->read(self::gzipOf([
            self::header(),
            self::account(),
            self::footer() + ['theme' => 'classic'],
        ])), false);
    }

    public function testReadsAMinimalValidFile(): void
    {
        $gzip = self::gzipOf([self::header(), self::account(), self::footer()]);

        $objects = iterator_to_array(self::reader()->read($gzip), false);

        self::assertCount(2, $objects);
        self::assertInstanceOf(BackupHeader::class, $objects[0]);
        self::assertSame(3, $objects[0]->schemaVersion);
        self::assertSame('source@example.com', $objects[0]->sourceEmail);
        self::assertInstanceOf(AccountLine::class, $objects[1]);
        self::assertSame('de', $objects[1]->locale);
        self::assertTrue($objects[1]->reading->scrapeFallbackEnabled);
        self::assertSame(MagazineStyle::Boxed, $objects[1]->reading->magazineStyle);
    }

    public function testReadsEveryFoundationKindInOrderAndNormalisesDatesToUtc(): void
    {
        $gzip = self::gzipOf([
            self::header(),
            self::account(),
            ['kind' => 'tag', 'name' => 'Tech', 'color' => '#aabbcc', 'icon' => 'bolt', 'position' => 2],
            self::feed(),
            ['kind' => 'subscription', 'feedUrl' => 'https://f.example/feed.xml', 'customTitle' => null,
                'position' => 0, 'markedReadUntil' => null, 'createdAt' => '2026-07-01T02:00:00+02:00',
                'tags' => [['name' => 'Tech', 'position' => 1]]],
            self::footer(['tag' => 1, 'feed' => 1, 'subscription' => 1]),
        ]);

        $objects = iterator_to_array(self::reader()->read($gzip), false);

        self::assertCount(5, $objects);
        self::assertInstanceOf(TagLine::class, $objects[2]);
        self::assertInstanceOf(FeedLine::class, $objects[3]);
        $subscription = $objects[4];
        self::assertInstanceOf(SubscriptionLine::class, $subscription);
        // +02:00 wall clock normalised to naive-UTC storage time.
        self::assertSame('2026-07-01 00:00:00', $subscription->createdAt->format('Y-m-d H:i:s'));
        self::assertSame('Tech', $subscription->tags[0]->name);
        // The fixture line above carries no switch, so each must default to true, as in a backup older than them.
        foreach (InclusionSurface::cases() as $surface) {
            self::assertTrue($subscription->inclusions->isIncludedIn($surface), $surface->name);
        }
    }

    public function testReadsAnEntryPartInOrder(): void
    {
        $gzip = self::gzipOf([
            self::header(1),
            self::entry(),
            self::entryState(),
            self::footer(['entry' => 1, 'entryState' => 1]),
        ]);

        $objects = iterator_to_array(self::reader()->read($gzip), false);

        self::assertCount(3, $objects);
        self::assertInstanceOf(EntryLine::class, $objects[1]);
        self::assertInstanceOf(EntryStateLine::class, $objects[2]);
    }

    public function testRefusesANewerSchemaVersion(): void
    {
        $gzip = self::gzipOf([self::bareHeader(4)]);

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessageMatches('/schema version/i');

        iterator_to_array(self::reader()->read($gzip), false);
    }

    public function testRefusesWhenTheFirstLineIsNotAHeader(): void
    {
        $gzip = self::gzipOf([self::account(), self::header(), self::footer()]);

        $this->expectException(InvalidBackupException::class);

        iterator_to_array(self::reader()->read($gzip), false);
    }

    public function testRefusesKindsOutOfOrder(): void
    {
        $gzip = self::gzipOf([
            self::header(),
            self::account(),
            ['kind' => 'subscription', 'feedUrl' => 'https://f.example/feed.xml', 'customTitle' => null,
                'position' => 0, 'markedReadUntil' => null, 'createdAt' => '2026-07-01T00:00:00+00:00',
                'tags' => []],
            ['kind' => 'feed', 'url' => 'https://f.example/feed.xml', 'siteUrl' => null, 'title' => null,
                'description' => null, 'faviconUrl' => null, 'sourceFormat' => 'xml'],
            self::footer(['subscription' => 1, 'feed' => 1]),
        ]);

        $this->expectException(InvalidBackupException::class);

        iterator_to_array(self::reader()->read($gzip), false);
    }

    public function testRefusesAFileWithoutAFooter(): void
    {
        // Simulates a truncation that happens to cut exactly at a line boundary.
        $gzip = self::gzipOf([self::header(), self::account()]);

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessageMatches('/truncated/i');

        iterator_to_array(self::reader()->read($gzip), false);
    }

    public function testRefusesAFooterWhoseCountsDisagree(): void
    {
        $gzip = self::gzipOf([
            self::header(),
            self::account(),
            ['kind' => 'tag', 'name' => 'Tech', 'color' => null, 'icon' => null, 'position' => 0],
            self::footer(['tag' => 2]),
        ]);

        $this->expectException(InvalidBackupException::class);

        iterator_to_array(self::reader()->read($gzip), false);
    }

    /**
     * A file written before `savedSearch` existed never declares
     * `counts.savedSearch` at all, and legitimately has zero such lines —
     * the missing key must default to zero rather than being refused.
     */
    public function testAcceptsAFooterMissingTheSavedSearchCountWhenThereAreNoSavedSearchLines(): void
    {
        $gzip = self::gzipOf([
            self::header(),
            self::account(),
            ['kind' => 'tag', 'name' => 'Tech', 'color' => null, 'icon' => null, 'position' => 0],
            self::footer(['tag' => 1]),
        ]);

        $objects = iterator_to_array(self::reader()->read($gzip), false);

        self::assertCount(3, $objects);
    }

    /**
     * The missing-key tolerance above must not swallow a genuinely
     * truncated or miscounted file: a footer that omits `counts.savedSearch`
     * while the file actually carries a `savedSearch` line is still refused.
     */
    public function testRefusesAFooterMissingTheSavedSearchCountWhenSavedSearchLinesArePresent(): void
    {
        $gzip = self::gzipOf([
            self::header(),
            self::account(),
            ['kind' => 'savedSearch', 'term' => 'climate', 'wholeWord' => false, 'phrase' => false, 'position' => 0],
            self::footer(),
        ]);

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessageMatches('/savedSearch/');

        iterator_to_array(self::reader()->read($gzip), false);
    }

    public function testRefusesLinesAfterTheFooter(): void
    {
        $gzip = self::gzipOf([
            self::header(), self::account(), self::footer(),
            ['kind' => 'tag', 'name' => 'Late', 'color' => null, 'icon' => null, 'position' => 0],
        ]);

        $this->expectException(InvalidBackupException::class);

        iterator_to_array(self::reader()->read($gzip), false);
    }

    public function testRefusesBrokenJsonWithTheLineNumber(): void
    {
        $ndjson = json_encode(self::header(), \JSON_THROW_ON_ERROR) . "\n{broken\n";
        $gzip = (string) gzencode($ndjson);

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessageMatches('/line 2/');

        iterator_to_array(self::reader()->read($gzip), false);
    }

    public function testRefusesAMistypedFieldNamingTheKey(): void
    {
        $gzip = self::gzipOf([
            self::header(),
            self::account(),
            ['kind' => 'tag', 'name' => 42, 'color' => null, 'icon' => null, 'position' => 0],
        ]);

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessageMatches('/name/');

        iterator_to_array(self::reader()->read($gzip), false);
    }

    public function testRefusesAFileMissingItsAccountLine(): void
    {
        $gzip = self::gzipOf([self::header(), self::footer()]);

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessageMatches('/account/i');

        iterator_to_array(self::reader()->read($gzip), false);
    }

    public function testRefusesAnEmptyDateStringInsteadOfDefaultingToNow(): void
    {
        $gzip = self::gzipOf([
            self::header(),
            self::account(),
            ['kind' => 'feed', 'url' => 'https://f.example/feed.xml', 'siteUrl' => null, 'title' => null,
                'description' => null, 'faviconUrl' => null, 'sourceFormat' => 'xml'],
            ['kind' => 'subscription', 'feedUrl' => 'https://f.example/feed.xml', 'customTitle' => null,
                'position' => 0, 'markedReadUntil' => null, 'createdAt' => '', 'tags' => []],
        ]);

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessageMatches('/createdAt/');

        iterator_to_array(self::reader()->read($gzip), false);
    }

    public function testAnEntryPartNeedsNoAccountLine(): void
    {
        $lines = iterator_to_array(self::reader()->read(self::gzipOf([
            self::header(1),
            self::entry(),
            self::entryState(),
            self::footer(['entry' => 1, 'entryState' => 1]),
        ])), false);

        self::assertInstanceOf(BackupHeader::class, $lines[0]);
        self::assertSame(1, $lines[0]->part);
        self::assertFalse($lines[0]->isFoundation());
        self::assertInstanceOf(EntryLine::class, $lines[1]);
        self::assertInstanceOf(EntryStateLine::class, $lines[2]);
    }

    public function testTheFoundationRefusesAnEntryLine(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Line 3 of kind "entry" does not belong in part 0.');

        iterator_to_array(self::reader()->read(self::gzipOf([
            self::header(0), self::account(), self::entry(), self::footer(['entry' => 1]),
        ])), false);
    }

    public function testAnEntryPartRefusesAFeedLine(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Line 2 of kind "feed" does not belong in part 1.');

        iterator_to_array(self::reader()->read(self::gzipOf([
            self::header(1), self::feed(), self::footer(['feed' => 1]),
        ])), false);
    }

    public function testTheFoundationMustDeclareItsPartsAndTotals(): void
    {
        $header = self::header(0);
        $header['parts'] = null;
        $this->expectException(InvalidBackupException::class);

        iterator_to_array(self::reader()->read(self::gzipOf([$header, self::account(), self::footer()])), false);
    }

    public function testFoundationWithPartsBelowOneButValidTotalsIsRefused(): void
    {
        $header = self::header(0);
        $header['parts'] = 0;
        $this->expectException(InvalidBackupException::class);

        iterator_to_array(self::reader()->read(self::gzipOf([$header, self::account(), self::footer()])), false);
    }

    public function testFoundationWithValidPartsButMissingTotalsIsRefused(): void
    {
        $header = self::header(0);
        $header['totals'] = null;
        $this->expectException(InvalidBackupException::class);

        iterator_to_array(self::reader()->read(self::gzipOf([$header, self::account(), self::footer()])), false);
    }

    public function testAnEntryPartDeclaringOnlyPartsIsRefused(): void
    {
        $header = self::header(1);
        $header['parts'] = 2;
        $this->expectException(InvalidBackupException::class);

        iterator_to_array(self::reader()->read(self::gzipOf([$header, self::footer()])), false);
    }

    public function testVersionTwoIsRefused(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Unsupported schema version 2; this instance reads version 3.');

        iterator_to_array(self::reader()->read(self::gzipOf([self::bareHeader(2)])), false);
    }

    public function testAPartOverTheEntryCeilingIsRefusedBeforeTheExtraLineIsYielded(): void
    {
        $lines = [self::header(1)];
        for ($index = 0; $index <= BackupReader::MAX_ENTRIES_PER_PART; ++$index) {
            $lines[] = ['guid' => "g-$index", 'guidHash' => hash('sha256', "g-$index")] + self::entry();
        }
        $yielded = 0;

        try {
            foreach (self::reader()->read(self::gzipOf($lines)) as $line) {
                $yielded += $line instanceof EntryLine ? 1 : 0;
            }
            self::fail('The ceiling did not trip.');
        } catch (InvalidBackupException $exception) {
            self::assertStringContainsString('more than 5000 entries', $exception->getMessage());
        }

        self::assertSame(BackupReader::MAX_ENTRIES_PER_PART, $yielded);
    }

    public function testAPartOverTheByteCeilingIsRefused(): void
    {
        // Two lines, each under the ceiling, that together inflate past it — so
        // the aggregate guard trips, not the per-line one.
        $entry = ['contentHtml' => str_repeat('a', intdiv(self::SMALL_CEILING, 2))] + self::entry();
        $lines = [self::header(1), $entry, ['guid' => 'g2', 'guidHash' => hash('sha256', 'g2')] + $entry];

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('The backup inflates past 8192 bytes.');

        self::drain(self::gzipOf($lines), self::SMALL_CEILING);
    }

    /** A gzip of nothing but newlines must count toward the byte ceiling: blank lines are counted before the skip. */
    public function testBlankLinesCountTowardTheByteCeiling(): void
    {
        $contents = json_encode(self::header(1), \JSON_THROW_ON_ERROR) . "\n"
            . json_encode(self::entry(), \JSON_THROW_ON_ERROR) . "\n";
        self::assertLessThan(self::SMALL_CEILING, \strlen($contents), 'Only the blank lines may cross the ceiling.');
        $gzip = (string) gzencode($contents . str_repeat("\n", self::SMALL_CEILING));

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessageMatches('/inflates past/');

        self::drain($gzip, self::SMALL_CEILING);
    }

    public function testAPartInflatingToExactlyTheCeilingIsAccepted(): void
    {
        $gzip = self::gzipOf([self::header(1), self::entry(), self::footer(['entry' => 1])]);

        self::assertSame(2, self::drain($gzip, self::inflatedBytesOf($gzip)));
    }

    public function testAPartInflatingOneByteOverTheCeilingIsRefused(): void
    {
        $gzip = self::gzipOf([self::header(1), self::entry(), self::footer(['entry' => 1])]);

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessageMatches('/inflates past/');

        self::drain($gzip, self::inflatedBytesOf($gzip) - 1);
    }

    private static function inflatedBytesOf(string $gzip): int
    {
        return \strlen((string) gzdecode($gzip));
    }

    /** @return int how many lines the reader yielded */
    private static function drain(string $gzip, int $maxInflatedBytes): int
    {
        $yielded = 0;
        foreach (new BackupReader(self::lines(), $maxInflatedBytes)->read($gzip) as $ignored) {
            unset($ignored);
            ++$yielded;
        }

        return $yielded;
    }
}
