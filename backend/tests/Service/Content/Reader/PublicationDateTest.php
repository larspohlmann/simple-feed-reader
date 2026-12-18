<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\Reader;

use App\Service\Content\Reader\PublicationDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class PublicationDateTest extends TestCase
{
    private const string PAGE_URL = 'https://site.test/news/story';

    private PublicationDate $publicationDate;

    protected function setUp(): void
    {
        $this->publicationDate = new PublicationDate(new MockClock('2026-12-18 12:00:00', 'UTC'));
    }

    public function testReadsTheArticleNodesDatePublished(): void
    {
        $head = $this->jsonLd(
            '{"@context":"https://schema.org","@type":"NewsArticle","datePublished":"2024-03-05T10:00:00Z"}',
        );

        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($head));
    }

    public function testReadsAnArticleInAGraph(): void
    {
        $head = $this->jsonLd('{"@graph":[{"@type":"WebPage"},{"@type":"BreadcrumbList"},'
            . '{"@type":"BlogPosting","datePublished":"2024-03-05T10:00:00Z"}]}');

        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($head));
    }

    public function testIgnoresAGraphThatIsAMap(): void
    {
        $head = $this->jsonLd('{"@graph":{"@type":"Article","datePublished":"2024-03-05T10:00:00Z"}}');

        self::assertNull($this->read($head));
    }

    public function testReadsAnArticleInATopLevelList(): void
    {
        $head = $this->jsonLd(
            '[{"@type":"Organization"},{"@type":"Article","datePublished":"2024-03-05T10:00:00Z"}]',
        );

        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($head));
    }

    public function testAcceptsATypeList(): void
    {
        $head = $this->jsonLd('{"@type":["NewsArticle","Article"],"datePublished":"2024-03-05T10:00:00Z"}');

        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($head));
    }

    public function testIgnoresDateModified(): void
    {
        $head = $this->jsonLd('{"@type":"Article","dateModified":"2024-03-05T10:00:00Z"}');

        self::assertNull($this->read($head));
    }

    public function testIgnoresArticlesNestedInProperties(): void
    {
        $head = $this->jsonLd('{"@type":"Article","hasPart":{"@type":"Article","datePublished":"2024-03-05T10:00:00Z"},'
            . '"relatedLink":[{"@type":"Article","datePublished":"2024-03-05T10:00:00Z"}]}');

        self::assertNull($this->read($head));
    }

    public function testIgnoresANonArticleNodesDate(): void
    {
        $head = $this->jsonLd('{"@type":"WebPage","datePublished":"2024-03-05T10:00:00Z"}');

        self::assertNull($this->read($head));
    }

    public function testTheNodeNamingThePageWins(): void
    {
        $head = $this->jsonLd('{"@graph":[{"@type":"Article","url":"https://site.test/other",'
            . '"datePublished":"2020-01-01"},'
            . '{"@type":"Article","mainEntityOfPage":{"@id":"https://site.test/news/story/"},'
            . '"datePublished":"2024-03-05T10:00:00Z"}]}');

        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($head));
    }

    public function testANodeNamesThePageByItsUrl(): void
    {
        $head = $this->jsonLd('{"@graph":[{"@type":"Article","url":"https://site.test/news/story",'
            . '"datePublished":"2024-03-05T10:00:00Z"},{"@type":"Article","datePublished":"2020-01-01"}]}');

        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($head));
    }

    public function testTheFirstMomentOf1990IsKept(): void
    {
        self::assertEquals($this->utc('1990-01-01 00:00:00'), $this->read($this->metaTag('1990-01-01T00:00:00Z')));
    }

    public function testSurroundingWhitespaceIsIgnored(): void
    {
        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($this->metaTag(' 2024-03-05T10:00:00Z ')));
    }

    public function testAFragmentDoesNotStopANodeNamingThePage(): void
    {
        $head = $this->jsonLd('{"@graph":[{"@type":"Article","@id":"https://site.test/news/story#article",'
            . '"datePublished":"2024-03-05T10:00:00Z"},{"@type":"Article","datePublished":"2020-01-01"}]}');

        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($head));
    }

    public function testANodeNamingThePageWithoutAUsableDateDoesNotBlockAgreeingNodes(): void
    {
        $head = $this->jsonLd('[{"@type":"Article","url":"https://site.test/news/story","datePublished":"yesterday"},'
            . '{"@type":"Article","datePublished":"2024-03-05T10:00:00Z"},'
            . '{"@type":"Article","datePublished":"2024-03-05T10:00:00Z"}]');

        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($head));
    }

    public function testAgreeingNodesGiveTheirDate(): void
    {
        $head = $this->jsonLd('[{"@type":"Article","datePublished":"2024-03-05T10:00:00Z"},'
            . '{"@type":"Article","datePublished":"2024-03-05T11:00:00+01:00"}]');

        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($head));
    }

    public function testDisagreeingNodesFallBackToTheMetaTag(): void
    {
        $head = $this->disagreeingNodes() . $this->metaTag('2023-06-01T08:00:00Z');

        self::assertEquals($this->utc('2023-06-01 08:00:00'), $this->read($head));
    }

    public function testDisagreeingNodesWithoutAMetaTagGiveNoDate(): void
    {
        self::assertNull($this->read($this->disagreeingNodes()));
    }

    public function testReadsTheMetaTag(): void
    {
        $head = $this->metaTag('2024-03-05T10:00:00+01:00');

        self::assertEquals($this->utc('2024-03-05 09:00:00'), $this->read($head));
    }

    public function testJsonLdComesBeforeTheMetaTag(): void
    {
        $head = $this->jsonLd('{"@type":"Article","datePublished":"2024-03-05T10:00:00Z"}')
            . $this->metaTag('2023-06-01T08:00:00Z');

        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($head));
    }

    public function testSkipsInvalidJsonLd(): void
    {
        $head = '<script type="application/ld+json">{not json</script>'
            . $this->jsonLd('{"@type":"Article","datePublished":"2024-03-05T10:00:00Z"}');

        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($head));
    }

    public function testANonStringDateIsNoDate(): void
    {
        $head = $this->jsonLd('{"@type":"Article","datePublished":1709632800}');

        self::assertNull($this->read($head));
    }

    public function testAZoneLessTimeIsReadAsUtc(): void
    {
        self::assertEquals($this->utc('2024-03-05 10:00:00'), $this->read($this->metaTag('2024-03-05T10:00:00')));
    }

    public function testTheLastSecondOfADayIsKept(): void
    {
        self::assertEquals($this->utc('2024-03-05 23:59:59'), $this->read($this->metaTag('2024-03-05T23:59:59Z')));
    }

    public function testADateOnlyIsMidnightUtc(): void
    {
        self::assertEquals($this->utc('2024-03-05 00:00:00'), $this->read($this->metaTag('2024-03-05')));
    }

    public function testReadsFractionsAndCompactOffsets(): void
    {
        self::assertEquals(
            $this->utc('2024-03-05 09:00:00.123'),
            $this->read($this->metaTag('2024-03-05T10:00:00.123+0100')),
        );
    }

    #[DataProvider('provideNotIso8601')]
    public function testRejectsWhatIsNotIso8601(string $value): void
    {
        self::assertNull($this->read($this->metaTag($value)));
    }

    /** @return iterable<string, array{string}> */
    public static function provideNotIso8601(): iterable
    {
        yield 'relative word' => ['yesterday'];
        yield 'now' => ['now'];
        yield 'rfc 2822' => ['Tue, 05 Mar 2024 10:00:00 GMT'];
        yield 'german' => ['05.03.2024'];
        yield 'rolled over month and day' => ['2024-13-45'];
        yield 'rolled over february' => ['2023-02-30'];
        yield 'impossible offset' => ['2024-03-05T10:00:00+99:99'];
        yield 'hour 24' => ['2024-03-05T24:00:00Z'];
        yield 'second 60' => ['2024-03-05T10:00:60Z'];
        yield 'empty' => [''];
    }

    #[DataProvider('providePlaceholders')]
    public function testRejectsAPlaceholderBefore1990(string $value): void
    {
        self::assertNull($this->read($this->metaTag($value)));
    }

    /** @return iterable<string, array{string}> */
    public static function providePlaceholders(): iterable
    {
        yield 'zero date' => ['0000-00-00'];
        yield 'epoch' => ['1970-01-01T00:00:00Z'];
        yield 'last second of 1989' => ['1989-12-31T23:59:59Z'];
    }

    public function testKeepsADateUpTo14HoursAhead(): void
    {
        self::assertEquals($this->utc('2026-12-19 02:00:00'), $this->read($this->metaTag('2026-12-19T02:00:00Z')));
    }

    public function testRejectsADateFurtherAhead(): void
    {
        self::assertNull($this->read($this->metaTag('2026-12-19T02:00:01Z')));
    }

    public function testAPageStatingNoDateHasNone(): void
    {
        self::assertNull($this->read('<title>x</title>'));
    }

    private function read(string $head): ?\DateTimeImmutable
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><html><head>' . $head . '</head><body></body></html>',
            LIBXML_NOERROR,
        );

        return $this->publicationDate->findPublishedAt($document, self::PAGE_URL);
    }

    private function jsonLd(string $json): string
    {
        return '<script type="application/ld+json">' . $json . '</script>';
    }

    private function metaTag(string $value): string
    {
        return '<meta property="article:published_time" content="' . $value . '">';
    }

    private function disagreeingNodes(): string
    {
        return $this->jsonLd('[{"@type":"Article","datePublished":"2024-03-05"},'
            . '{"@type":"Article","datePublished":"2020-01-01"}]');
    }

    private function utc(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
