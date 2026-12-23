<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Repository\EntryListRow;
use App\Service\Library\EntryList\EntryStates;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;

final class EntryStatesScenarioTest extends PerfTestCase
{
    private const int PAGE_SIZE = 100;

    public function testTheStatesOfAPageOfStoryEntries(): void
    {
        $states = $this->service(EntryStates::class);
        $userId = $this->mainUser()->requireId();
        $entryIds = $this->seededIds()->findBusiestStoryEntryIds($userId, self::PAGE_SIZE);
        self::assertNotSame(
            [],
            array_filter(
                $states->findForUser($userId, $entryIds),
                static fn (EntryListRow $row): bool => $row->enrichment->groupings->story !== null,
            ),
            'No seeded entry of the page names a story.',
        );

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $states->findForUser($userId, $entryIds),
            new PlanPin(
                'RelatedStoryEntryListRepository::findStoryIdsByEntry',
                'trending_story_entry',
                'IDX_8C835665BA364942',
            ),
            new PlanPin(
                'TrendingStoryEntryListRepository::countMembersByStory',
                'trending_story_entry',
                'IDX_8C835665AA5D4036',
            ),
        );
    }
}
