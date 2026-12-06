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
        $this->assertSearch('"Photography 1130"');
    }

    private function assertSearch(string $input): void
    {
        $search = self::getContainer()->get(LikeEntrySearch::class);
        self::assertInstanceOf(LikeEntrySearch::class, $search);
        $query = new EntrySearchQuery($this->mainUser()->requireId(), SearchTermsModel::fromInput($input));

        $statements = $this->captureStatements(static fn () => $search->search($query));

        self::assertNotSame([], $statements);
        $this->assertPlans($this->scenarioName(), ScenarioKind::Request, $statements);
    }
}
