<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Repository\EntryListPage;
use App\Service\Curation\Trending\Model\RelatedStoryEntriesModel;
use App\Service\Curation\Trending\RelatedStoryEntries;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;

final class RelatedStoryEntriesScenarioTest extends PerfTestCase
{
    private const string LIST_MEMBERS = 'RelatedStoryEntryListRepository::listMembers';

    private const string COUNT_MEMBERS = 'RelatedStoryEntryListRepository::countMembers';

    private const string STORY_IDS = 'RelatedStoryEntryListRepository::findStoryIds';

    public function testRelatedToAnEntry(): void
    {
        $related = $this->service(RelatedStoryEntries::class);
        $user = $this->mainUser();
        $entryId = $this->seededIds()->findBusiestStoryEntryId($user->requireId());

        $this->assertRelatedScenario(
            fn (): RelatedStoryEntriesModel => $related->listForEntry($user, $entryId, new EntryListPage()),
            new PlanPin(self::STORY_IDS, 'trending_story_entry', 'IDX_8C835665BA364942'),
        );
    }

    public function testRelatedToALink(): void
    {
        $related = $this->service(RelatedStoryEntries::class);
        $user = $this->mainUser();
        $url = $this->seededIds()->findBusiestStoryLinkUrl($user->requireId());

        $this->assertRelatedScenario(
            fn (): RelatedStoryEntriesModel => $related->listForLink($user, $url, new EntryListPage()),
            new PlanPin(self::STORY_IDS, 'shared_link', 'uniq_shared_link_url_hash'),
            new PlanPin(self::STORY_IDS, 'entry', 'idx_entry_url_hash'),
        );
    }

    /** @param \Closure(): RelatedStoryEntriesModel $scenario */
    private function assertRelatedScenario(\Closure $scenario, PlanPin ...$storyIdsPins): void
    {
        self::assertNotSame(0, $scenario()->memberCount, 'The seeded story lists no related article.');
        $pins = [
            ...$storyIdsPins,
            new PlanPin(self::LIST_MEMBERS, 'entry', 'PRIMARY'),
            new PlanPin(self::COUNT_MEMBERS, 'entry', 'PRIMARY'),
        ];
        $this->assertScenario(ScenarioKind::Request, $scenario, ...$pins);
    }
}
