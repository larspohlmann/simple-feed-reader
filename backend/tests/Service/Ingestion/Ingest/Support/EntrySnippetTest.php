<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Ingest\Support;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Service\Ingestion\Ingest\Support\EntrySnippet;
use PHPUnit\Framework\TestCase;

final class EntrySnippetTest extends TestCase
{
    public function testReturnsPlainTextWithoutMarkup(): void
    {
        self::assertSame(
            'Hello there',
            EntrySnippet::from('<p>Hello <strong>there</strong></p>'),
        );
    }

    public function testDropsALeadingImageLink(): void
    {
        self::assertSame(
            'The real summary.',
            EntrySnippet::from('<a href="https://x"><img src="https://i/a.jpg" alt=""/></a> The real summary.'),
        );
    }

    public function testReturnsNullForAnImageOnlyBody(): void
    {
        self::assertNull(EntrySnippet::from('<a href="https://x"><img src="https://i/a.jpg" alt=""/></a>'));
    }

    public function testReturnsNullForTheLiteralNoneArtifact(): void
    {
        self::assertNull(EntrySnippet::from('<a href="https://x"><img src="https://i/a.jpg" alt=""/></a> None'));
    }

    public function testReturnsNullForTheLiteralUndefinedArtifact(): void
    {
        self::assertNull(EntrySnippet::from('undefined'));
    }

    public function testKeepsNoneWhenItIsPartOfARealSentence(): void
    {
        self::assertSame(
            'None of the proposals survived the vote.',
            EntrySnippet::from('None of the proposals survived the vote.'),
        );
    }

    public function testReturnsNullForNull(): void
    {
        self::assertNull(EntrySnippet::from(null));
    }

    public function testCollapsesWhitespace(): void
    {
        self::assertSame('a b c', EntrySnippet::from("a\n  b\t\tc"));
    }

    public function testTruncationIsMultibyteSafe(): void
    {
        $body = str_repeat('é', 600);

        self::assertSame(str_repeat('é', 499) . '…', EntrySnippet::from($body));
    }

    public function testCutsAtAWordBoundaryAndClosesWithAnEllipsis(): void
    {
        $body = str_repeat('word ', 99) . 'democratic community';

        self::assertSame(str_repeat('word ', 98) . 'word…', EntrySnippet::from($body));
    }

    public function testPutsEachBlockAndLineBreakOnALineOfItsOwn(): void
    {
        self::assertSame(
            "one\ntwo\nthree",
            EntrySnippet::from('<p>one</p><p>two<br>three</p>'),
        );
    }

    public function testKeepsAWordWholeAcrossAnInlineImage(): void
    {
        self::assertSame('one two', EntrySnippet::from('<p>one<img src="https://i/a.jpg" alt="">two</p>'));
    }

    public function testKeepsAPostWholeUpToThePostLimit(): void
    {
        $post = '<p>' . str_repeat('word ', 200) . '</p><p>Last paragraph.</p>';

        self::assertSame(trim(str_repeat('word ', 200)) . "\nLast paragraph.", EntrySnippet::fromPost($post));
    }

    public function testClipsAnOutlierPostAtThePostLimit(): void
    {
        self::assertSame(str_repeat('word ', 598) . 'word…', EntrySnippet::fromPost(str_repeat('word ', 1000)));
    }

    public function testRejectsAJunkPostLikeAJunkSummary(): void
    {
        self::assertNull(EntrySnippet::fromPost('<p>null</p>'));
    }

    public function testAPostTakesThePostLimit(): void
    {
        $body = str_repeat('word ', 150);

        $post = self::entryHeadedBy(Headline::derived('word'));

        self::assertSame(trim($body), EntrySnippet::fromEntryAndBody($post, $body));
    }

    public function testAnArticleTakesTheSummaryLimit(): void
    {
        self::assertSame(
            str_repeat('word ', 98) . 'word…',
            EntrySnippet::fromEntryAndBody(self::entryHeadedBy(Headline::fromFeed('Title')), str_repeat('word ', 150)),
        );
    }

    private static function entryHeadedBy(Headline $headline): Entry
    {
        $now = new \DateTimeImmutable('2026-12-01T00:00:00Z');
        $entry = new Entry(new Feed('https://example.com/feed'), 'guid', null, $headline->text, $now, $now);
        $entry->setHeadline($headline);

        return $entry;
    }
}
