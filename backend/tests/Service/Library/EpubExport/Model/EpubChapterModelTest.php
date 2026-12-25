<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport\Model;

use App\Service\Library\EpubExport\Model\EpubChapterModel;
use App\Service\Library\EpubExport\Model\EpubNote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EpubChapterModelTest extends TestCase
{
    #[DataProvider('chapters')]
    public function testAStoredChapterReadsBackTheSame(EpubChapterModel $chapter): void
    {
        self::assertEquals($chapter, EpubChapterModel::parseStoreEntry($chapter->toStoreEntry()));
    }

    /** @return iterable<string, array{EpubChapterModel}> */
    public static function chapters(): iterable
    {
        $publishedAt = new \DateTimeImmutable('2026-12-24 10:00:00');

        yield 'all fields' => [new EpubChapterModel(
            ' Título ',
            'Feed',
            'Jana Steger',
            $publishedAt,
            'https://example.com/a?b=1&c=2',
            EpubNote::Preview,
            "<p>a\n\"b\"</p>",
        )];
        yield 'only what every article has' => [new EpubChapterModel('', '', null, $publishedAt, null, null, '')];
        foreach (['0000-00-00', '-9999-01-01', '0000-01-01', '0787-01-01', '2026-12-24T10:00:00+02:00'] as $date) {
            yield 'dated ' . $date => [self::buildDated(new \DateTimeImmutable($date))];
        }
        yield 'a five-digit year' => [self::buildDated($publishedAt->setDate(12026, 1, 2))];
        yield 'a five-digit year before Christ' => [self::buildDated($publishedAt->setDate(-12026, 1, 2))];
    }

    public function testAChapterStoredWithAPlainYearStillReads(): void
    {
        $entry = '{"title":"a","feedTitle":"b","publishedAt":"2026-12-24T10:00:00+00:00","html":""}';

        self::assertEquals(
            new \DateTimeImmutable('2026-12-24T10:00:00+00:00'),
            EpubChapterModel::parseStoreEntry($entry)?->publishedAt,
        );
    }

    private static function buildDated(\DateTimeImmutable $publishedAt): EpubChapterModel
    {
        return new EpubChapterModel('Title', 'Feed', null, $publishedAt, null, null, '');
    }

    public function testBrokenUtf8DoesNotStopTheStoring(): void
    {
        $chapter = new EpubChapterModel("a\xC3b", 'Feed', null, new \DateTimeImmutable('2026-12-24'), null, null, '');

        self::assertSame("a\u{FFFD}b", EpubChapterModel::parseStoreEntry($chapter->toStoreEntry())?->title);
    }

    #[DataProvider('foreignEntries')]
    public function testAnythingElseIsNoChapter(string $entry): void
    {
        self::assertNull(EpubChapterModel::parseStoreEntry($entry));
    }

    /** @return iterable<string, array{string}> */
    public static function foreignEntries(): iterable
    {
        yield 'empty' => [''];
        yield 'cut short' => ['{"title":"a","feedTitle":'];
        yield 'no text' => ['{"title":"a","feedTitle":"b","publishedAt":"2026-12-24T10:00:00+00:00"}'];
        yield 'no title' => ['{"feedTitle":"b","publishedAt":"2026-12-24T10:00:00+00:00","html":""}'];
        yield 'no feed' => ['{"title":"a","publishedAt":"2026-12-24T10:00:00+00:00","html":""}'];
        yield 'no date' => ['{"title":"a","feedTitle":"b","publishedAt":"yesterday","html":""}'];
    }
}
