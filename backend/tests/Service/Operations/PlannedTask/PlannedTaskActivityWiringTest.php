<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\PlannedTask;

use App\Enum\PlannedTask;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;
use App\Service\Operations\PlannedTask\PlannedTaskActivity;
use App\Tests\DbTestCase;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final class PlannedTaskActivityWiringTest extends DbTestCase
{
    public function testEveryWiredFeatureNamesAtLeastOneTask(): void
    {
        $features = self::getContainer()->get('test.feature_uses');
        self::assertInstanceOf(\Traversable::class, $features);

        foreach ($features as $feature) {
            self::assertInstanceOf(FeatureUseInterface::class, $feature);
            self::assertNotEmpty($feature->plannedTasks(), $feature::class);
        }
    }

    public function testOnAnEmptyDatabaseExactlyTheFeatureBoundTasksAreInactive(): void
    {
        $activity = self::getContainer()->get(PlannedTaskActivity::class);
        self::assertInstanceOf(PlannedTaskActivity::class, $activity);

        $inactive = array_values(array_filter(
            PlannedTask::cases(),
            static fn (PlannedTask $task): bool => !$activity->isActive($task),
        ));

        self::assertSame($this->expectedInactiveTasks(), $inactive);
    }

    /** @return list<PlannedTask> */
    private function expectedInactiveTasks(): array
    {
        $featureBound = [
            PlannedTask::Digests,
            PlannedTask::RecommendationRunsStart,
            PlannedTask::ProfileRunsStart,
            PlannedTask::RecommendationRunsAdvance,
            PlannedTask::LinkCards,
            PlannedTask::EpubExports,
            PlannedTask::ProfileImages,
            PlannedTask::HiddenProfiles,
            PlannedTask::SavedSearchMemberships,
            PlannedTask::YourStream,
            PlannedTask::Rules,
            PlannedTask::PrivateFeedSync,
            PlannedTask::NotificationPoll,
            PlannedTask::Trending,
            PlannedTask::YourStreamWords,
            PlannedTask::StoryAi,
        ];
        if ($this->entityManager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            return $featureBound;
        }

        return [...$featureBound, PlannedTask::PlannerStatistics];
    }
}
