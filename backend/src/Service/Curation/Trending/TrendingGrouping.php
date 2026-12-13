<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Enum\FeedLanguage;
use App\Enum\TrendingWindow;
use App\Repository\TrendingEntryRepository;
use App\Repository\UserRepository;
use App\Service\Curation\Trending\Model\TrendingStoryModel;
use App\Service\Curation\Trending\Pass\HeadlineAnalyser;
use App\Service\Curation\Trending\Pass\HeadlineWindow;
use App\Service\Curation\Trending\Pass\SharedArticles;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Stemming\WordEquivalents;

/** Reads one window's entries and groups them into stories, in memory; writing them is the builder's (#2017). */
final readonly class TrendingGrouping
{
    public function __construct(
        private TrendingEntryRepository $windowEntries,
        private HeadlineFiller $filler,
        private WordEquivalents $equivalents,
        private StoryLinks $storyLinks,
        private StoryGrouping $storyGrouping,
        private NaiveUtcClock $clock,
        private CardLanguage $cardLanguage,
        private UserRepository $users,
    ) {
    }

    public function collect(int $userId, TrendingWindow $window): TrendingRun
    {
        $now = $this->clock->now();
        $since = $window->startBefore($now);
        $run = new TrendingRun(
            $window,
            $since,
            new HeadlineWindow($this->filler),
            FeedLanguage::tryFrom($this->users->find($userId)?->getLocale() ?? ''),
        );
        $sharedArticles = new SharedArticles($this->cardLanguage);
        $analyser = new HeadlineAnalyser($this->equivalents, $now);
        foreach ($this->windowEntries->windowEntries($userId, $since) as $windowRow) {
            $entry = $windowRow->entry;
            $analysis = $analyser->analyse($entry, $sharedArticles->buildArticle($entry));
            $run->add($entry, $entry->links->urlHashes(), $analysis);
        }

        return $run;
    }

    /** @return list<TrendingStoryModel> every group, however few feeds it spans */
    public function groups(TrendingRun $run): array
    {
        return array_map(
            static fn (array $entryIds): TrendingStoryModel => self::buildStory($run, $entryIds),
            $this->storyGrouping->group($run, $this->storyLinks->between($run)),
        );
    }

    /** @return list<TrendingStoryModel> the groups spanning enough feeds a reader could see them trend */
    public function stories(TrendingRun $run): array
    {
        return array_values(array_filter(
            $this->groups($run),
            static fn (TrendingStoryModel $story): bool => $story->outletCount() >= TrendingWindow::MULTIPLE_SOURCES,
        ));
    }

    /** @param non-empty-list<int> $entryIds */
    private static function buildStory(TrendingRun $run, array $entryIds): TrendingStoryModel
    {
        $members = array_map($run->readMember(...), $entryIds);
        $times = array_map($run->readEffectiveTime(...), $entryIds);

        return new TrendingStoryModel($members, self::instant(min($times)), self::instant(max($times)));
    }

    private static function instant(int $unixSeconds): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $unixSeconds);
    }
}
