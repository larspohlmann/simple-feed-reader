<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\SurfaceTallies;
use App\Tests\Performance\Plan\ScenarioKind;

final class CountsScenarioTest extends PerfTestCase
{
    public function testCountsPoll(): void
    {
        $tallies = self::getContainer()->get(SurfaceTallies::class);
        self::assertInstanceOf(SurfaceTallies::class, $tallies);
        $user = $this->mainUser();

        $statements = $this->captureStatements(
            static fn () => $tallies->buildTallies($user, TrendingWindow::Day),
        );

        $origins = array_map(static fn (CapturedStatement $statement): string => $statement->origin, $statements);
        self::assertContains('UnreadCountRepository::perSubscription', $origins);
        self::assertContains('SubscriptionEntryCountRepository::forUser', $origins);
        $this->assertPlans('counts', ScenarioKind::Request, $statements);
    }
}
