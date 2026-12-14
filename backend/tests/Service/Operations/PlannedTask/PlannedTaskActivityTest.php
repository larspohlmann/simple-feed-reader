<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\PlannedTask;

use App\Enum\PlannedTask;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;
use App\Service\Operations\PlannedTask\PlannedTaskActivity;
use App\Tests\Support\UnusedFeatureUse;
use PHPUnit\Framework\TestCase;

final class PlannedTaskActivityTest extends TestCase
{
    public function testATaskNoFeatureNamesIsActive(): void
    {
        $activity = new PlannedTaskActivity([$this->feature([PlannedTask::Trending], false)]);

        self::assertTrue($activity->isActive(PlannedTask::Refresh));
    }

    public function testATaskWhoseFeatureIsNotInUseIsInactive(): void
    {
        $activity = new PlannedTaskActivity([$this->feature([PlannedTask::Trending], false)]);

        self::assertFalse($activity->isActive(PlannedTask::Trending));
    }

    public function testATaskWhoseFeatureIsInUseIsActive(): void
    {
        $activity = new PlannedTaskActivity([$this->feature([PlannedTask::Trending], true)]);

        self::assertTrue($activity->isActive(PlannedTask::Trending));
    }

    public function testATaskTwoFeaturesNameIsActiveWhenEitherIsInUse(): void
    {
        $activity = new PlannedTaskActivity([
            $this->feature([PlannedTask::RecommendationRunsAdvance], false),
            $this->feature([PlannedTask::RecommendationRunsAdvance], true),
        ]);

        self::assertTrue($activity->isActive(PlannedTask::RecommendationRunsAdvance));
    }

    public function testAnUnusedFeatureIsNotAskedAboutOtherTasks(): void
    {
        $feature = new class implements FeatureUseInterface {
            public function plannedTasks(): array
            {
                return [PlannedTask::Trending];
            }

            public function isInUse(): bool
            {
                throw new \LogicException('isInUse() must not be asked for a task the feature does not name.');
            }
        };

        self::assertTrue((new PlannedTaskActivity([$feature]))->isActive(PlannedTask::Refresh));
    }

    public function testTheInactiveTasksAreThoseEveryNamingFeatureLeavesUnused(): void
    {
        $activity = new PlannedTaskActivity([
            $this->feature([PlannedTask::Trending], false),
            $this->feature([PlannedTask::RecommendationRunsAdvance, PlannedTask::ProfileRunsStart], false),
            $this->feature([PlannedTask::RecommendationRunsAdvance], true),
        ]);

        self::assertSame([PlannedTask::ProfileRunsStart, PlannedTask::Trending], $activity->findInactiveTasks());
    }

    public function testAFeatureInUseKeepsEveryTaskItNamesActive(): void
    {
        $activity = new PlannedTaskActivity([
            $this->feature([PlannedTask::YourStream, PlannedTask::YourStreamWords], true),
        ]);

        self::assertSame([], $activity->findInactiveTasks());
    }

    public function testListingTheInactiveTasksAsksEachFeatureOnce(): void
    {
        $feature = new UnusedFeatureUse(PlannedTask::Trending, PlannedTask::Digests);

        (new PlannedTaskActivity([$feature]))->findInactiveTasks();

        self::assertSame(1, $feature->questions);
    }

    /** @param non-empty-list<PlannedTask> $tasks */
    private function feature(array $tasks, bool $inUse): FeatureUseInterface
    {
        return new readonly class ($tasks, $inUse) implements FeatureUseInterface {
            /** @param non-empty-list<PlannedTask> $tasks */
            public function __construct(private array $tasks, private bool $inUse)
            {
            }

            public function plannedTasks(): array
            {
                return $this->tasks;
            }

            public function isInUse(): bool
            {
                return $this->inUse;
            }
        };
    }
}
