<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest\Support;

use App\Entity\Entry;
use App\Service\Foundation\Text\Support\EntryExcerpt;
use App\Service\Foundation\Text\Support\EntryPlainText;
use App\Service\Foundation\Text\Support\WordBoundary;

/**
 * An entry body as PLAIN TEXT (EntryPlainText's rules), a line per block, clipped at a word boundary. Never sanitized:
 * it may hold literal <, > and &, so render it as text only, never with |raw or innerHTML.
 */
final class EntrySnippet
{
    private const int MAX_LENGTH = 500;

    public static function from(?string $html): ?string
    {
        return self::clip($html, self::MAX_LENGTH);
    }

    /** A post's list card shows its whole text, so only an outlier is clipped. */
    public static function fromPost(?string $html): ?string
    {
        return self::clip($html, EntryExcerpt::POST_MAX_LENGTH);
    }

    public static function fromEntryAndBody(Entry $entry, ?string $html): ?string
    {
        return self::clip($html, $entry->isTitleDerived() ? EntryExcerpt::POST_MAX_LENGTH : self::MAX_LENGTH);
    }

    private static function clip(?string $html, int $maxLength): ?string
    {
        $text = EntryPlainText::linesFromHtml($html);

        return $text === null ? null : WordBoundary::clipped($text, $maxLength);
    }

    private function __construct()
    {
    }
}
