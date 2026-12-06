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
        $counter = self::getContainer()->get(ReadingActivityCounter::class);
        self::assertInstanceOf(ReadingActivityCounter::class, $counter);
        $user = $this->mainUser();

        $this->assertScenario(static fn () => $counter->activity($user));
    }

    public function testLabelTallies(): void
    {
        $labels = self::getContainer()->get(LabelRepository::class);
        self::assertInstanceOf(LabelRepository::class, $labels);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(static fn () => $labels->countTalliesForUser($userId));
    }

    public function testRecommendationSummary(): void
    {
        $provider = self::getContainer()->get(RecommendationForYouSummaryProvider::class);
        self::assertInstanceOf(RecommendationForYouSummaryProvider::class, $provider);
        $user = $this->mainUser();

        $this->assertScenario(static fn () => $provider->forUser($user));
    }

    private function assertScenario(callable $scenario): void
    {
        $statements = $this->captureStatements($scenario);

        self::assertNotSame([], $statements);
        $this->assertPlans($this->scenarioName(), ScenarioKind::Request, $statements);
    }
}
