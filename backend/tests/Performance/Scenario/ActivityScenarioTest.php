<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Repository\LabelRepository;
use App\Service\Curation\Recommendation\Feed\RecommendationForYouSummaryProvider;
use App\Service\Library\Reading\ReadingActivityCounter;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;

final class ActivityScenarioTest extends PerfTestCase
{
    public function testReadingActivity(): void
    {
        $counter = $this->service(ReadingActivityCounter::class);
        $user = $this->mainUser();

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $counter->activity($user),
            new PlanPin('SubscriptionActivityRepository::countArrivalsPerDay', 'entry', 'idx_entry_feed_created'),
            new PlanPin('SubscriptionActivityRepository::countReadsPerDay', 'entry_state', 'idx_entry_state_viewed_at'),
        );
    }

    public function testLabelTallies(): void
    {
        $labels = $this->service(LabelRepository::class);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $labels->countTalliesForUser($userId),
            new PlanPin('LabelRepository::countFolders', 'entry', 'idx_entry_fold_keys'),
        );
    }

    public function testLabelRuleCounts(): void
    {
        $labels = $this->service(LabelRepository::class);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $labels->countByRuleForUser($userId),
            new PlanPin('LabelRepository::countByRuleForUser', 'entry', 'idx_entry_fold_keys'),
        );
    }

    public function testRecommendationSummary(): void
    {
        $provider = $this->service(RecommendationForYouSummaryProvider::class);
        $user = $this->mainUser();

        $this->assertScenario(ScenarioKind::Request, static fn () => $provider->forUser($user));
    }
}
