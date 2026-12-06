<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Repository\LabelRepository;
use App\Service\Curation\Recommendation\Feed\RecommendationForYouSummaryProvider;
use App\Service\Library\Reading\ReadingActivityCounter;
use App\Tests\Performance\Plan\ScenarioKind;

final class ActivityScenarioTest extends PerfTestCase
{
    public function testReadingActivity(): void
    {
        $counter = $this->service(ReadingActivityCounter::class);
        $user = $this->mainUser();

        $this->assertScenario(ScenarioKind::Request, static fn () => $counter->activity($user));
    }

    public function testLabelTallies(): void
    {
        $labels = $this->service(LabelRepository::class);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(ScenarioKind::Request, static fn () => $labels->countTalliesForUser($userId));
    }

    public function testRecommendationSummary(): void
    {
        $provider = $this->service(RecommendationForYouSummaryProvider::class);
        $user = $this->mainUser();

        $this->assertScenario(ScenarioKind::Request, static fn () => $provider->forUser($user));
    }
}
