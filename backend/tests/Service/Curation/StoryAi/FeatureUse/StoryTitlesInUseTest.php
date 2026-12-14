<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\StoryAi\FeatureUse;

use App\Entity\AiProviderSettings;
use App\Entity\ReadingSettings;
use App\Entity\StorySettings;
use App\Entity\User;
use App\Enum\PlannedTask;
use App\Repository\UserRepository;
use App\Service\Curation\StoryAi\FeatureUse\StoryTitlesInUse;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Tests\DbTestCase;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\SeedsUsers;

final class StoryTitlesInUseTest extends DbTestCase
{
    use SeedsUsers;

    private RecommendationRunFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = RecommendationRunFixtures::fromContainer(self::getContainer());
    }

    public function testNamesTheStoryAiTask(): void
    {
        self::assertSame([PlannedTask::StoryAi], $this->check()->plannedTasks());
    }

    public function testInUseForATrendingReaderWhoseActiveConnectionWritesText(): void
    {
        $this->fixtures->seedReadyAiSettings($this->reader('titles-active@example.test'));

        self::assertTrue($this->check()->isInUse());
    }

    public function testNotInUseWhenTheReaderSwitchedTrendingOff(): void
    {
        $reader = $this->reader('titles-trending-off@example.test');
        $this->fixtures->seedReadyAiSettings($reader);
        $this->entityManager->getRepository(ReadingSettings::class)->find($reader)?->setTrendingEnabled(false);
        $this->entityManager->flush();

        self::assertFalse($this->check()->isInUse());
    }

    public function testNotInUseWhenTheReaderSwitchedTitlesOff(): void
    {
        $reader = $this->reader('titles-off@example.test');
        $this->fixtures->seedReadyAiSettings($reader);
        $this->storeSettings($reader, null, false);

        self::assertFalse($this->check()->isInUse());
    }

    public function testNotInUseWhenTheActiveConnectionScores(): void
    {
        $this->fixtures->seedReadyScoringSettings($this->reader('titles-scoring@example.test'));

        self::assertFalse($this->check()->isInUse());
    }

    public function testInUseWhenThePickedConnectionWritesText(): void
    {
        $reader = $this->reader('titles-picked@example.test');
        $this->fixtures->seedReadyScoringSettings($reader);
        $this->storeSettings($reader, $this->fixtures->seedInactiveAiSettingsFor($reader, 'm'), true);

        self::assertTrue($this->check()->isInUse());
    }

    public function testNotInUseWhenThePickedConnectionCannotWriteThoughTheActiveOneCan(): void
    {
        $reader = $this->reader('titles-picked-scoring@example.test');
        $this->fixtures->seedReadyAiSettings($reader);
        $this->storeSettings($reader, $this->fixtures->seedInactiveScoringSettings($reader), true);

        self::assertFalse($this->check()->isInUse());
    }

    public function testNotInUseWhenOnlyAnUnpickedInactiveConnectionWritesText(): void
    {
        $reader = $this->reader('titles-unpicked@example.test');
        $this->fixtures->seedReadyScoringSettings($reader);
        $this->fixtures->seedInactiveAiSettingsFor($reader, 'm');

        self::assertFalse($this->check()->isInUse());
    }

    public function testNotInUseForAReaderWhoLeftLongAgo(): void
    {
        $reader = $this->reader('titles-gone@example.test');
        $this->fixtures->seedReadyAiSettings($reader);
        $reader->setLastLoginAt(new \DateTimeImmutable(\sprintf('-%d days', UserRepository::TRENDING_ACTIVE_DAYS + 1)));
        $this->entityManager->flush();

        self::assertFalse($this->check()->isInUse());
    }

    private function reader(string $email): User
    {
        $reader = $this->user($email);
        $reader->setLastLoginAt(new \DateTimeImmutable());
        $this->entityManager->flush();

        return $reader;
    }

    private function storeSettings(User $reader, ?AiProviderSettings $writingConnection, bool $titlesEnabled): void
    {
        $settings = new StorySettings($reader);
        $settings->update($writingConnection, $titlesEnabled);
        $this->entityManager->persist($settings);
        $this->entityManager->flush();
    }

    private function check(): StoryTitlesInUse
    {
        $users = self::getContainer()->get(UserRepository::class);
        $clock = self::getContainer()->get(NaiveUtcClock::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(NaiveUtcClock::class, $clock);

        return new StoryTitlesInUse($users, $clock);
    }
}
