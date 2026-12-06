<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Repository\EntrySearchQuery;
use App\Service\Library\Search\EntrySearch\LikeEntrySearch;
use App\Service\Library\Search\Model\SearchTermsModel;
use App\Tests\Performance\Plan\ScenarioKind;

final class SearchScenarioTest extends PerfTestCase
{
    public function testSearchCommonWord(): void
    {
        $this->assertSearch('Cooking');
    }

    public function testSearchRarePhrase(): void
    {
        $title = $this->seededIds()->findSubscribedEntryTitle($this->mainUser()->requireId());

        $this->assertSearch('"' . $title . '"');
    }

    private function assertSearch(string $input): void
    {
        $search = $this->service(LikeEntrySearch::class);
        $query = new EntrySearchQuery($this->mainUser()->requireId(), SearchTermsModel::fromInput($input));

        $this->assertScenario(ScenarioKind::Request, function () use ($search, $query, $input): void {
            self::assertNotSame([], $search->search($query)->rows, 'The search for ' . $input . ' matched no row.');
        });
    }
}
