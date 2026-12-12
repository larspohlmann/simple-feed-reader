<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Summary;

use App\Service\Curation\Summary\Support\SummaryLength;
use App\Service\Curation\Summary\Support\SummaryText;
use PHPUnit\Framework\TestCase;

final class SummaryTextTest extends TestCase
{
    public function testALongSourceIsCutOnAWholeWordWithoutSplittingACharacter(): void
    {
        $source = str_repeat('Größe 🙂 ', 3125);

        $cut = SummaryText::fromSource($source);

        self::assertLessThanOrEqual(SummaryLength::MAX_SOURCE_CHARS, mb_strlen($cut));
        self::assertGreaterThan(SummaryLength::MAX_SOURCE_CHARS - 8, mb_strlen($cut));
        self::assertTrue(mb_check_encoding($cut, 'UTF-8'));
        self::assertStringStartsWith($cut . ' ', $source);
    }

    public function testWhitespaceIsCollapsedAndTrimmed(): void
    {
        self::assertSame('One two three', SummaryText::fromSource("  One\n\n two\t\u{00A0}three \n"));
    }

    public function testAWordEndingExactlyAtTheLimitIsKept(): void
    {
        $source = str_repeat('a', SummaryLength::MAX_SOURCE_CHARS - 2) . ' b c';

        self::assertSame(
            str_repeat('a', SummaryLength::MAX_SOURCE_CHARS - 2) . ' b',
            SummaryText::fromSource($source),
        );
    }

    public function testOneUnbrokenRunIsCutAtTheLimit(): void
    {
        self::assertSame(
            SummaryLength::MAX_SOURCE_CHARS,
            mb_strlen(SummaryText::fromSource(str_repeat('ß', SummaryLength::MAX_SOURCE_CHARS + 5))),
        );
    }

    public function testAnAnswerStillInsideItsLeadingThinkingBlockIsEmpty(): void
    {
        self::assertSame('', SummaryText::fromAnswer('<think>abc'));
        self::assertSame('', SummaryText::fromAnswer("\n<thi"));
    }

    public function testAClosedLeadingThinkingBlockIsDropped(): void
    {
        self::assertSame('Hello', SummaryText::fromAnswer("<think>abc</think>\n Hello "));
    }

    public function testAnAnswerThatOnlyMentionsThinkingIsKept(): void
    {
        self::assertSame('It explains <think> tags.', SummaryText::fromAnswer('It explains <think> tags.'));
    }

    public function testWordsAreRunsOfNonSpace(): void
    {
        self::assertSame(4, SummaryText::countWords(" Größe 🙂\n«quoted» end. "));
        self::assertSame(0, SummaryText::countWords(" \n "));
    }
}
