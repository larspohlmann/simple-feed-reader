<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Recommendation\FeatureUse;

use App\Entity\ProfileRun;
use App\Entity\ProfileSettingsValues;
use App\Enum\PlannedTask;
use App\Enum\ProfileRunTrigger;
use App\Repository\ProfileRunRepository;
use App\Repository\RecommendationRunRepository;
use App\Service\Curation\Recommendation\FeatureUse\ActiveRunsInUse;
use App\Service\Curation\Recommendation\Settings\RecommendationSettingsWriter;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;
use App\Service\Operations\PlannedTask\PlannedTaskActivity;
use App\Tests\DbTestCase;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\SeedsUsers;

final class ActiveRunsInUseTest extends DbTestCase
{
    use SeedsUsers;

    private const string CREATED_AT = '2026-12-14 09:00:00';

    private RecommendationRunFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = RecommendationRunFixtures::fromContainer(self::getContainer());
    }

    public function testNamesTheAdvanceTask(): void
    {
        self::assertSame([PlannedTask::RecommendationRunsAdvance], $this->check()->plannedTasks());
    }

    public function testNotInUseWithoutARun(): void
    {
        self::assertFalse($this->check()->isInUse());
    }

    public function testInUseForAnActiveRunWhoseAccountLostItsConnection(): void
    {
        $this->fixtures->createRun($this->user('advance-run@example.test'));
        $this->entityManager->flush();

        self::assertTrue($this->check()->isInUse());
    }

    public function testInUseForAnActiveProfileRun(): void
    {
        $this->entityManager->persist(new ProfileRun(
            $this->user('advance-profile@example.test'),
            ProfileRunTrigger::Scheduled,
            new \DateTimeImmutable(self::CREATED_AT),
        ));
        $this->entityManager->flush();

        self::assertTrue($this->check()->isInUse());
    }

    public function testNotInUseForAFinishedRun(): void
    {
        $run = $this->fixtures->createRun($this->user('advance-finished@example.test'));
        $run->fail('irrelevant', new \DateTimeImmutable(self::CREATED_AT));
        $this->entityManager->flush();

        self::assertFalse($this->check()->isInUse());
    }

    public function testTheAdvanceTaskIsIdleWhenNoFeatureNamingItIsInUse(): void
    {
        $this->fixtures->seedReadyAiSettings($this->user('advance-idle@example.test'));

        self::assertFalse($this->activity()->isActive(PlannedTask::RecommendationRunsAdvance));
    }

    public function testTheAdvanceTaskRunsWhileAStartIsInUse(): void
    {
        $owner = $this->user('advance-scheduled@example.test');
        $this->fixtures->seedReadyAiSettings($owner);
        $writer = self::getContainer()->get(RecommendationSettingsWriter::class);
        self::assertInstanceOf(RecommendationSettingsWriter::class, $writer);
        $writer->saveProfileSettings($owner, new ProfileSettingsValues(6, null, 40, 80));

        self::assertTrue($this->activity()->isActive(PlannedTask::RecommendationRunsAdvance));
    }

    private function activity(): PlannedTaskActivity
    {
        $wired = self::getContainer()->get('test.feature_uses');
        self::assertInstanceOf(\Traversable::class, $wired);

        $features = [];
        foreach ($wired as $feature) {
            self::assertInstanceOf(FeatureUseInterface::class, $feature);
            $features[] = $feature;
        }

        return new PlannedTaskActivity($features);
    }

    private function check(): ActiveRunsInUse
    {
        $runs = self::getContainer()->get(RecommendationRunRepository::class);
        $profileRuns = self::getContainer()->get(ProfileRunRepository::class);
        self::assertInstanceOf(RecommendationRunRepository::class, $runs);
        self::assertInstanceOf(ProfileRunRepository::class, $profileRuns);

        return new ActiveRunsInUse($runs, $profileRuns);
    }
}
