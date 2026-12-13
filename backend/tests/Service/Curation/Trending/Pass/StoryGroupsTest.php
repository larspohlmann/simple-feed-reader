<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Pass;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\StoryLinkModel;
use App\Service\Curation\Trending\Pass\LinkedPairs;
use App\Service\Curation\Trending\Pass\StoryGroups;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Tests\Support\TrendingRuns;
use PHPUnit\Framework\TestCase;

final class StoryGroupsTest extends TestCase
{
    public function testAnEntryJoinsASeededGroupItLinksToHalfOf(): void
    {
        $links = [new StoryLinkModel(1, 5, 20.0), new StoryLinkModel(2, 5, 18.0)];
        $groups = new StoryGroups(self::buildRun(5), LinkedPairs::fromLinks($links));
        $groups->seed([1, 2, 3, 4]);

        $groups->consider($links[0]);

        self::assertSame([[1, 2, 3, 4, 5]], $groups->groups());
    }

    public function testAnEntryLinkingToFewerThanHalfOfASeededGroupStaysOut(): void
    {
        $link = new StoryLinkModel(1, 5, 20.0);
        $groups = new StoryGroups(self::buildRun(5), LinkedPairs::fromLinks([$link]));
        $groups->seed([1, 2, 3, 4]);

        $groups->consider($link);

        self::assertSame([[1, 2, 3, 4]], $groups->groups());
    }

    public function testTwoSeededGroupsMergeWhenHalfTheirSamplePairsLink(): void
    {
        $links = [new StoryLinkModel(1, 3, 20.0), new StoryLinkModel(2, 4, 18.0)];
        $groups = new StoryGroups(self::buildRun(4), LinkedPairs::fromLinks($links));
        $groups->seed([1, 2]);
        $groups->seed([3, 4]);

        $groups->consider($links[0]);

        self::assertSame([[1, 2, 3, 4]], $groups->groups());
    }

    public function testTwoSeededGroupsStayApartWhenFewerThanHalfTheirSamplePairsLink(): void
    {
        $link = new StoryLinkModel(1, 3, 20.0);
        $groups = new StoryGroups(self::buildRun(4), LinkedPairs::fromLinks([$link]));
        $groups->seed([1, 2]);
        $groups->seed([3, 4]);

        $groups->consider($link);

        self::assertSame([[1, 2], [3, 4]], $groups->groups());
    }

    private static function buildRun(int $entryCount): TrendingRun
    {
        $run = TrendingRuns::of(TrendingWindow::Day);
        foreach (range(1, $entryCount) as $entryId) {
            $entry = TrendingRuns::entry(
                $entryId,
                $entryId * 10,
                'Headline number ' . $entryId,
                \sprintf('2031-05-14 %02d:00:00', $entryId),
            );
            $run->add($entry, [], TrendingRuns::analyse($entry));
        }

        return $run;
    }
}
