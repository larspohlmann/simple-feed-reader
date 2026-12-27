<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Curation\Trending\Model\NewSourcesModel;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\StoryLifespanModel;

final class RankedStories
{
    public static function build(int $storyId, int $outletCount, int $newSourceCount = 0): RankedStoryModel
    {
        return new RankedStoryModel(
            $storyId,
            $outletCount,
            new \DateTimeImmutable('2031-05-14 10:00:00'),
            new StoryLifespanModel(
                new \DateTimeImmutable('2031-05-14 08:00:00'),
                new \DateTimeImmutable('2031-05-14 10:00:00'),
            ),
            new NewSourcesModel($newSourceCount, new \DateTimeImmutable('2031-05-14 08:00:00')),
        );
    }
}
