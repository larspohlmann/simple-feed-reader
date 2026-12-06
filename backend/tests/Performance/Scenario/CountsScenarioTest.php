<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\SurfaceTallies;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;

final class CountsScenarioTest extends PerfTestCase
{
    public function testCountsPoll(): void
    {
        $tallies = $this->service(SurfaceTallies::class);
        $user = $this->mainUser();

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $tallies->buildTallies($user, TrendingWindow::Day),
            new PlanPin('UnreadCountRepository::perSubscription', 'entry', 'idx_entry_feed_root'),
            new PlanPin('SubscriptionEntryCountRepository::forUser', 'entry', 'idx_entry_feed_root'),
        );
    }
}
