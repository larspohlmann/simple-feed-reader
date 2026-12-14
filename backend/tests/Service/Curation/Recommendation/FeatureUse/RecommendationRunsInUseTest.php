<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Recommendation\FeatureUse;

use App\Entity\RecommendationPoolLimits;
use App\Entity\RecommendationSettings;
use App\Entity\RecommendationSettingsValues;
use App\Entity\User;
use App\Enum\PlannedTask;
use App\Enum\RecommendationBatchSize;
use App\Repository\RecommendationSettingsRepository;
use App\Service\Curation\Recommendation\FeatureUse\RecommendationRunsInUse;
use App\Service\Curation\Recommendation\Settings\RecommendationSettingsWriter;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Tests\DbTestCase;
use App\Tests\Support\AiProviderSettingsFactory;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\SeedsUsers;

final class RecommendationRunsInUseTest extends DbTestCase
{
    use SeedsUsers;

    private RecommendationRunFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = RecommendationRunFixtures::fromContainer(self::getContainer());
    }

    public function testNamesTheStartAndAdvanceTasks(): void
    {
        self::assertSame(
            [PlannedTask::RecommendationRunsStart, PlannedTask::RecommendationRunsAdvance],
            $this->check()->plannedTasks(),
        );
    }

    public function testInUseForAScheduledAccountWithAReadyConnection(): void
    {
        $owner = $this->user('for-you-use@example.test');
        $this->fixtures->seedReadyAiSettings($owner);
        $this->schedule($owner);

        self::assertTrue($this->check()->isInUse());
    }

    public function testInUseForAScheduledAccountOnAScoringConnection(): void
    {
        $owner = $this->user('for-you-scoring@example.test');
        $this->fixtures->seedReadyScoringSettings($owner);
        $this->schedule($owner);

        self::assertTrue($this->check()->isInUse());
    }

    public function testNotInUseWhenTheActiveConnectionHasNoModel(): void
    {
        $owner = $this->user('for-you-no-model@example.test');
        $connection = AiProviderSettingsFactory::build($owner);
        $this->entityManager->persist($connection);
        $owner->setActiveAiProviderSettings($connection);
        $this->entityManager->flush();
        $this->schedule($owner);

        self::assertFalse($this->check()->isInUse());
    }

    public function testNotInUseWhenOnlyAnInactiveConnectionIsReady(): void
    {
        $owner = $this->user('for-you-inactive@example.test');
        $this->fixtures->seedInactiveAiSettingsFor($owner, 'm');
        $this->schedule($owner);

        self::assertFalse($this->check()->isInUse());
    }

    public function testNotInUseWithoutASchedule(): void
    {
        $this->fixtures->seedReadyAiSettings($this->user('for-you-manual@example.test'));

        self::assertFalse($this->check()->isInUse());
    }

    public function testNotInUseForASuspendedAccount(): void
    {
        $owner = $this->user('for-you-suspended@example.test');
        $this->fixtures->seedReadyAiSettings($owner);
        $this->schedule($owner);
        $owner->suspend();
        $this->entityManager->flush();

        self::assertFalse($this->check()->isInUse());
    }

    private function schedule(User $owner): void
    {
        $writer = self::getContainer()->get(RecommendationSettingsWriter::class);
        self::assertInstanceOf(RecommendationSettingsWriter::class, $writer);
        $writer->save($owner, new RecommendationSettingsValues(
            guidancePrompt: null,
            favoritesCap: RecommendationSettings::DEFAULT_FAVORITES_CAP,
            poolLimits: RecommendationPoolLimits::defaults(),
            contextWindow: null,
            batchSize: RecommendationBatchSize::Medium,
            debugEnabled: false,
            autoGenerateIntervalHours: 6,
        ));
    }

    private function check(): RecommendationRunsInUse
    {
        $settings = self::getContainer()->get(RecommendationSettingsRepository::class);
        $clock = self::getContainer()->get(NaiveUtcClock::class);
        self::assertInstanceOf(RecommendationSettingsRepository::class, $settings);
        self::assertInstanceOf(NaiveUtcClock::class, $clock);

        return new RecommendationRunsInUse($settings, $clock);
    }
}
