<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Support;

use App\Service\Curation\Trending\Model\WindowEntryModel;

final class EntryAnalysisInput
{
    /** Bump only when a change to the analysis alters its output; never derive it from the build or the deploy. */
    public const int VERSION = 1;

    public static function buildHash(WindowEntryModel $entry): string
    {
        $card = $entry->links->storyCard();

        return hash('xxh128', json_encode(
            [
                self::VERSION,
                $entry->title,
                $entry->titleDerived,
                $entry->summary,
                $entry->language?->value,
                $card?->url,
                $card?->title,
                $card?->description,
                $card?->language?->value,
                $card?->siteName,
            ],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    private function __construct()
    {
    }
}
