<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Enum\FeedLanguage;
use App\Enum\TrendingWindow;
use App\Repository\TrendingEntryAnalysisRepository;
use App\Repository\TrendingEntryRepository;
use App\Repository\UserRepository;
use App\Service\Curation\Trending\Model\StoryBuildModel;
use App\Service\Curation\Trending\Model\TrendingStoryModel;
use App\Service\Curation\Trending\Pass\HeadlineAnalyser;
use App\Service\Curation\Trending\Pass\HeadlineWindow;
use App\Service\Curation\Trending\Pass\SharedArticles;
use App\Service\Curation\Trending\Pass\StoredAnalyses;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Service\Foundation\Stemming\WordEquivalents;
use Psr\Log\LoggerInterface;

/**
 * Reads one window's entries and groups them into stories, in memory; writing them is the builder's (#2017).
 * Collecting also saves every analysis the shared store lacked or held for a changed entry (#2906).
 */
final readonly class TrendingGrouping
{
    public function __construct(
        private TrendingEntryRepository $windowEntries,
        private HeadlineFiller $filler,
        private WordEquivalents $equivalents,
        private StoryLinks $storyLinks,
        private StoryGrouping $storyGrouping,
        private CardLanguage $cardLanguage,
        private UserRepository $users,
        private TrendingEntryAnalysisRepository $analyses,
        private LoggerInterface $logger,
    ) {
    }

    public function collect(StoryBuildModel $build): TrendingRun
    {
        $run = new TrendingRun(
            $build->window,
            $build->since,
            new HeadlineWindow($this->filler),
            FeedLanguage::tryFrom($this->users->find($build->userId)?->getLocale() ?? ''),
        );
        $storedAnalyses = new StoredAnalyses(
            new HeadlineAnalyser($this->equivalents, $build->builtAt),
            new SharedArticles($this->cardLanguage),
            $this->analyses,
            $this->logger,
        );
        foreach ($this->windowEntries->windowEntries($build->userId, $build->since) as $windowRow) {
            $run->addRow($windowRow, $storedAnalyses->resolve($windowRow));
        }
        $storedAnalyses->saveQueued();

        return $run;
    }

    /** @return list<TrendingStoryModel> every group, however few feeds it spans */
    public function groups(TrendingRun $run): array
    {
        return array_map(
            $run->buildStory(...),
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
}
