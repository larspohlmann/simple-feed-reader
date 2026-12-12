<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Summary;

use App\Entity\AiProviderSettings;
use App\Entity\SummarySettings;
use App\Entity\User;
use App\Service\Curation\Summary\SummarySettingsProvider;
use App\Tests\DbTestCase;
use App\Tests\Support\AiProviderSettingsFactory;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\SeedsUsers;

final class SummarySettingsProviderTest extends DbTestCase
{
    use SeedsUsers;

    private RecommendationRunFixtures $fixtures;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = RecommendationRunFixtures::fromContainer(self::getContainer());
        $this->owner = $this->user('summary-provider@example.test');
    }

    public function testNoRowMeansOnWithTheActiveChatConnection(): void
    {
        $active = $this->fixtures->seedReadyAiSettingsFor($this->owner, 'qwen3-14b');

        self::assertSame($active, $this->provider()->findWritingConnection($this->owner));
        self::assertTrue($this->provider()->forUser($this->owner)->enabled);
    }

    public function testNoConnectionWritesWhileSummariesAreOff(): void
    {
        $this->fixtures->seedReadyAiSettingsFor($this->owner, 'qwen3-14b');
        $this->storeSettings(null, false);

        self::assertNull($this->provider()->findWritingConnection($this->owner));
        $model = $this->provider()->forUser($this->owner);
        self::assertFalse($model->enabled);
        self::assertNotNull($model->connection);
    }

    public function testNoConnectionWritesWhenTheOnlyOneIsNotReady(): void
    {
        $notReady = AiProviderSettingsFactory::build($this->owner, 'Fresh');
        $this->entityManager->persist($notReady);
        $this->owner->setActiveAiProviderSettings($notReady);
        $this->entityManager->flush();

        self::assertNull($this->provider()->findWritingConnection($this->owner));
        self::assertSame([], $this->provider()->forUser($this->owner)->candidates);
    }

    public function testAChosenConnectionWinsOverTheActiveOne(): void
    {
        $this->fixtures->seedReadyAiSettingsFor($this->owner, 'qwen3-14b');
        $chosen = $this->fixtures->seedInactiveAiSettingsFor($this->owner, 'gpt-4o');
        $this->storeSettings($chosen, true);

        self::assertSame($chosen, $this->provider()->findWritingConnection($this->owner));
    }

    private function storeSettings(?AiProviderSettings $connection, bool $enabled): void
    {
        $settings = new SummarySettings($this->owner);
        $settings->update($connection, $enabled);
        $this->entityManager->persist($settings);
        $this->entityManager->flush();
    }

    private function provider(): SummarySettingsProvider
    {
        $provider = self::getContainer()->get(SummarySettingsProvider::class);
        self::assertInstanceOf(SummarySettingsProvider::class, $provider);

        return $provider;
    }
}
