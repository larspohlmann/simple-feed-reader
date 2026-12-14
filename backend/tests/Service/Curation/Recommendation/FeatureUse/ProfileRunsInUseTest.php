<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Recommendation\FeatureUse;

use App\Entity\AiProviderSettings;
use App\Entity\ProfileSettingsValues;
use App\Entity\User;
use App\Enum\PlannedTask;
use App\Repository\RecommendationSettingsRepository;
use App\Service\Curation\Recommendation\FeatureUse\ProfileRunsInUse;
use App\Service\Curation\Recommendation\Settings\RecommendationSettingsWriter;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Tests\DbTestCase;
use App\Tests\Support\AiProviderSettingsFactory;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\SeedsUsers;

final class ProfileRunsInUseTest extends DbTestCase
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
            [PlannedTask::ProfileRunsStart, PlannedTask::RecommendationRunsAdvance],
            $this->check()->plannedTasks(),
        );
    }

    public function testInUseForAScheduledAccountWhoseActiveConnectionCanBuildTheProfile(): void
    {
        $owner = $this->user('profile-use@example.test');
        $this->fixtures->seedReadyAiSettings($owner);
        $this->schedule($owner, null);

        self::assertTrue($this->check()->isInUse());
    }

    public function testNotInUseWhenTheActiveConnectionHasNoModel(): void
    {
        $owner = $this->user('profile-no-model@example.test');
        $connection = AiProviderSettingsFactory::build($owner);
        $this->entityManager->persist($connection);
        $owner->setActiveAiProviderSettings($connection);
        $this->entityManager->flush();
        $this->schedule($owner, null);

        self::assertFalse($this->check()->isInUse());
    }

    public function testNotInUseWhenTheActiveConnectionScores(): void
    {
        $owner = $this->user('profile-scoring@example.test');
        $this->fixtures->seedReadyScoringSettings($owner);
        $this->schedule($owner, null);

        self::assertFalse($this->check()->isInUse());
    }

    public function testInUseWhenThePickedConnectionCanBuildTheProfileThoughTheActiveOneScores(): void
    {
        $owner = $this->user('profile-picked@example.test');
        $this->fixtures->seedReadyScoringSettings($owner);
        $this->schedule($owner, $this->fixtures->seedInactiveAiSettingsFor($owner, 'm'));

        self::assertTrue($this->check()->isInUse());
    }

    public function testNotInUseWhenThePickedConnectionCannotBuildTheProfileThoughTheActiveOneCan(): void
    {
        $owner = $this->user('profile-picked-scoring@example.test');
        $this->fixtures->seedReadyAiSettings($owner);
        $this->schedule($owner, $this->fixtures->seedInactiveScoringSettings($owner));

        self::assertFalse($this->check()->isInUse());
    }

    public function testNotInUseWithoutASchedule(): void
    {
        $owner = $this->user('profile-manual@example.test');
        $this->fixtures->seedReadyAiSettings($owner);
        $this->writer()->saveProfileSettings($owner, new ProfileSettingsValues(null, null, 40, 80));

        self::assertFalse($this->check()->isInUse());
    }

    public function testNotInUseForASuspendedAccount(): void
    {
        $owner = $this->user('profile-suspended@example.test');
        $this->fixtures->seedReadyAiSettings($owner);
        $this->schedule($owner, null);
        $owner->suspend();
        $this->entityManager->flush();

        self::assertFalse($this->check()->isInUse());
    }

    private function schedule(User $owner, ?AiProviderSettings $pickedConnection): void
    {
        $this->writer()->saveProfileSettings($owner, new ProfileSettingsValues(6, $pickedConnection, 40, 80));
    }

    private function writer(): RecommendationSettingsWriter
    {
        $writer = self::getContainer()->get(RecommendationSettingsWriter::class);
        self::assertInstanceOf(RecommendationSettingsWriter::class, $writer);

        return $writer;
    }

    private function check(): ProfileRunsInUse
    {
        $settings = self::getContainer()->get(RecommendationSettingsRepository::class);
        $clock = self::getContainer()->get(NaiveUtcClock::class);
        self::assertInstanceOf(RecommendationSettingsRepository::class, $settings);
        self::assertInstanceOf(NaiveUtcClock::class, $clock);

        return new ProfileRunsInUse($settings, $clock);
    }
}
