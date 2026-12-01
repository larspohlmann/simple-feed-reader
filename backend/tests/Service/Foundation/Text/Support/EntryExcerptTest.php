<?php

declare(strict_types=1);

namespace App\Tests\Service\Foundation\Text\Support;

use App\Service\Foundation\Text\Support\EntryExcerpt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntryExcerptTest extends TestCase
{
    public function testPrefersTheSummaryWhenPresent(): void
    {
        self::assertSame(
            'Summary text.',
            EntryExcerpt::fromSummaryOrContent('Summary text.', '<p>Body text.</p>'),
        );
    }

    public function testFallsBackToTheBodyWhenTheSummaryIsEmpty(): void
    {
        self::assertSame(
            'Body text.',
            EntryExcerpt::fromSummaryOrContent('', '<p>Body text.</p>'),
        );
    }

    public function testFallsBackToTheBodyWhenTheSummaryIsNull(): void
    {
        self::assertSame(
            'Body text.',
            EntryExcerpt::fromSummaryOrContent(null, '<p>Body text.</p>'),
        );
    }

    public function testReturnsAnEmptyStringWhenBothAreEmpty(): void
    {
        self::assertSame('', EntryExcerpt::fromSummaryOrContent(null, null));
    }

    public function testAPostKeepsItsWholeSummaryWithItsLineBreaks(): void
    {
        $text = str_repeat('word ', 150) . "end.\nSecond paragraph.";

        self::assertSame($text, EntryExcerpt::fromPost("  " . $text . "\n", '<p>Body text.</p>'));
    }

    public function testAPostWithoutASummaryFallsBackToItsWholeBodyWithItsLineBreaks(): void
    {
        $words = trim(str_repeat('word ', 150));

        self::assertSame($words . "\nSecond.", EntryExcerpt::fromPost(' ', '<p>' . $words . '</p><p>Second.</p>'));
    }

    #[DataProvider('nullLeakProvider')]
    public function testFallsBackToTheBodyForANullLeakSummary(string $junk): void
    {
        self::assertSame('Body text.', EntryExcerpt::fromSummaryOrContent($junk, '<p>Body text.</p>'));
    }

    #[DataProvider('nullLeakProvider')]
    public function testFallsThroughANullLeakBodyToAnEmptyString(string $junk): void
    {
        self::assertSame('', EntryExcerpt::fromSummaryOrContent(null, $junk));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nullLeakProvider(): iterable
    {
        yield 'none' => ['none'];
        yield 'null' => ['null'];
        yield 'undefined' => ['undefined'];
        yield 'nil' => ['nil'];
        yield 'n/a' => ['n/a'];
        yield 'dash' => ['-'];
        yield 'em dash' => ['—'];
        yield 'uppercase' => ['NONE'];
    }

    public function testDecodesHtmlEntitiesInTheBody(): void
    {
        self::assertSame(
            'Q&A with the team',
            EntryExcerpt::fromSummaryOrContent(null, 'Q&amp;A with the team'),
        );
    }

    public function testCutsLongTextAtAWordBoundary(): void
    {
        $word = 'lorem ';
        $body = str_repeat($word, 200);

        $excerpt = EntryExcerpt::fromSummaryOrContent(null, $body);

        self::assertLessThanOrEqual(500, mb_strlen($excerpt));
        self::assertSame('lorem', mb_substr($excerpt, -5));
        self::assertStringNotContainsString('  ', $excerpt);
    }

    public function testTruncationIsMultibyteSafe(): void
    {
        $word = 'straße ';
        $body = str_repeat($word, 100);

        $excerpt = EntryExcerpt::fromSummaryOrContent(null, $body);

        // 'ß' is two bytes: a byte-based cut lands mid-character here, unlike
        // a character-based one, so this pins the exact word-boundary result.
        self::assertSame(496, mb_strlen($excerpt));
        self::assertSame(rtrim(str_repeat($word, 71)), $excerpt);
    }

    /** 500 characters but 999 bytes: a byte-length check would trim the trailing word a character check keeps. */
    public function testDoesNotTruncateTextAtOrUnderTheCharacterLimitEvenWhenItsByteLengthIsOver(): void
    {
        $body = str_repeat('é', 490) . ' ' . str_repeat('é', 9);

        self::assertSame($body, EntryExcerpt::fromSummaryOrContent(null, $body));
    }

    public function testKeepsTextAtOrUnderTheLimitUnchanged(): void
    {
        $body = str_repeat('a', 500);

        self::assertSame($body, EntryExcerpt::fromSummaryOrContent(null, $body));
    }

    /**
     * No space in the first 500 chars: the hard cut must win, not '' or the
     * full 600.
     */
    public function testFallsBackToAHardCutWhenThereIsNoSpaceToBreakOn(): void
    {
        $expected = str_repeat('a', 500);

        self::assertSame($expected, EntryExcerpt::fromSummaryOrContent(null, str_repeat('a', 600)));
    }

    public function testFallsBackToAHardCutWhenTheBodyIsHtmlWithNoSpaceInTheFirst500Characters(): void
    {
        $expected = str_repeat('a', 500);
        $body = '<p>' . str_repeat('a', 600) . ' with a trailing word</p>';

        self::assertSame($expected, EntryExcerpt::fromSummaryOrContent(null, $body));
    }

    public function testAnInlineImageBecomesAWordBoundary(): void
    {
        self::assertSame(
            'text more',
            EntryExcerpt::fromSummaryOrContent(null, 'text<img src="https://i/a.jpg" alt=""/>more'),
        );
    }
}
