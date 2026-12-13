<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Enum\FeedLanguage;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\EntryAnalysisModel;
use App\Service\Curation\Trending\Model\EntryLinksModel;
use App\Service\Curation\Trending\Model\SharedArticleModel;
use App\Service\Curation\Trending\Model\WindowEntryModel;
use App\Service\Curation\Trending\Model\WindowLinkCardModel;
use App\Service\Curation\Trending\Model\WindowRowModel;
use App\Service\Curation\Trending\Pass\HeadlineAnalyser;
use App\Service\Curation\Trending\Pass\HeadlineWindow;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Service\Foundation\Stemming\WordEquivalents;

final class TrendingRuns
{
    public const string VOLCANO_HEADLINE = 'Vulkan Ausbruch Island';
    public const string VOLCANO_REPLY_HEADLINE = 'Island: Vulkan Ausbruch heute';
    public const string ANALYSED_AT = '2031-05-14 12:00:00';

    private static ?WordEquivalents $equivalents = null;

    public static function of(TrendingWindow $window): TrendingRun
    {
        return new TrendingRun(
            $window,
            new \DateTimeImmutable('2031-05-07 12:00:00', new \DateTimeZone('UTC')),
            new HeadlineWindow(TrendingWiring::filler()),
        );
    }

    /** @param list<string> $headlines one entry per headline, ids from 1, each in its own feed */
    public static function buildHeadlineRun(
        TrendingWindow $window,
        array $headlines,
        string $effectiveDate,
    ): TrendingRun {
        $run = self::of($window);
        foreach ($headlines as $index => $headline) {
            $entry = self::entry($index + 1, $index + 1, $headline, $effectiveDate);
            self::addEntry($run, $entry);
        }

        return $run;
    }

    /** Adds the entry as the window reads it, its own link and its card carrying the URL hashes, in that order. */
    public static function addEntry(
        TrendingRun $run,
        WindowEntryModel $entry,
        ?string $ownHash = null,
        ?string $cardHash = null,
    ): void {
        $analysedAt = new \DateTimeImmutable(self::ANALYSED_AT, new \DateTimeZone('UTC'));
        $analysis = self::analyse($entry);
        $run->addRow(new WindowRowModel(self::carrying($entry, $ownHash, $cardHash), $analysedAt, null), $analysis);
    }

    public static function analyse(WindowEntryModel $entry, ?SharedArticleModel $article = null): EntryAnalysisModel
    {
        self::$equivalents ??= StemmingWiring::equivalents();
        $analysedAt = new \DateTimeImmutable(self::ANALYSED_AT, new \DateTimeZone('UTC'));

        return (new HeadlineAnalyser(self::$equivalents, $analysedAt))->analyse($entry, $article);
    }

    public static function entry(int $id, int $feedId, string $title, string $effectiveDate): WindowEntryModel
    {
        return self::entryIn(null, $id, $feedId, $title, $effectiveDate);
    }

    public static function germanEntry(int $id, int $feedId, string $title, string $effectiveDate): WindowEntryModel
    {
        return self::entryIn(FeedLanguage::German, $id, $feedId, $title, $effectiveDate);
    }

    private static function entryIn(
        ?FeedLanguage $language,
        int $id,
        int $feedId,
        string $title,
        string $effectiveDate,
    ): WindowEntryModel {
        return new WindowEntryModel(
            $id,
            $feedId,
            $language,
            $title,
            false,
            null,
            new \DateTimeImmutable($effectiveDate, new \DateTimeZone('UTC')),
            new EntryLinksModel(null, null, null),
        );
    }

    private static function carrying(WindowEntryModel $entry, ?string $ownHash, ?string $cardHash): WindowEntryModel
    {
        if ($ownHash === null) {
            return $entry;
        }
        $cardUrl = 'https://card.test/' . $cardHash;
        $card = $cardHash === null
            ? $entry->links->card
            : new WindowLinkCardModel(crc32($cardHash), $cardHash, $cardUrl, '', null, '', null);

        return new WindowEntryModel(
            $entry->id,
            $entry->feedId,
            $entry->language,
            $entry->title,
            $entry->titleDerived,
            $entry->summary,
            $entry->effectiveDate,
            new EntryLinksModel($ownHash, $entry->links->articleUrl, $card),
            $entry->canonicalItemId,
            $entry->crossPostHash,
        );
    }

    private function __construct()
    {
    }
}
