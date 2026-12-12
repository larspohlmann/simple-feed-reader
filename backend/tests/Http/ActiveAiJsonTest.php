<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\ModelDescriptor;
use App\Entity\User;
use App\Http\ActiveAiJson;
use App\Service\Curation\Summary\SummarySettingsProvider;
use App\Tests\DbTestCase;
use App\Tests\Support\AiProviderSettingsFactory;
use App\Tests\Support\RecommendationCapabilitiesJsons;

/** The `ai` block reads an association, not a column: it must report the ACTIVE configuration, not just any. */
final class ActiveAiJsonTest extends DbTestCase
{
    public function testAnAccountWithNoActiveConfigurationIsNotReadyAndHasNoCapabilities(): void
    {
        self::assertSame(
            [
                'ready' => false,
                'model' => null,
                'capabilities' => null,
                'summaries' => ['available' => false, 'model' => null],
            ],
            $this->json()->from($this->user()),
        );
    }

    public function testTheActiveConfigurationReportsItsModelAndItsKindsCapabilities(): void
    {
        $user = $this->user();
        $this->activate($user, 'Work OpenAI', 'gpt-4o-mini');

        self::assertSame(
            [
                'ready' => true,
                'model' => 'gpt-4o-mini',
                'capabilities' => RecommendationCapabilitiesJsons::LLM,
                'summaries' => ['available' => true, 'model' => 'gpt-4o-mini'],
            ],
            $this->json()->from($user),
        );
    }

    /** Not ready, yet an engine: readiness is the model, capabilities are the connection's. */
    public function testAnActiveConfigurationWithoutAModelIsNotReadyButHasCapabilities(): void
    {
        $user = $this->user();
        $fresh = AiProviderSettingsFactory::build($user, 'Fresh');
        $this->entityManager->persist($fresh);
        $user->setActiveAiProviderSettings($fresh);
        $this->entityManager->flush();

        self::assertSame(
            [
                'ready' => false,
                'model' => null,
                'capabilities' => RecommendationCapabilitiesJsons::LLM,
                'summaries' => ['available' => false, 'model' => null],
            ],
            $this->json()->from($user),
        );
    }

    /** A verified configuration that never became active must not change the reported state. */
    public function testASecondNonActiveConfigurationDoesNotChangeTheReportedState(): void
    {
        $user = $this->user();
        $this->activate($user, 'Work OpenAI', 'gpt-4o-mini');
        $other = AiProviderSettingsFactory::build($user, 'Personal OpenRouter');
        $this->entityManager->persist($other);
        $other->chooseModel(
            new ModelDescriptor('claude-3-haiku', null),
            new \DateTimeImmutable('2026-08-09T09:06:00Z'),
        );

        self::assertSame(
            [
                'ready' => true,
                'model' => 'gpt-4o-mini',
                'capabilities' => RecommendationCapabilitiesJsons::LLM,
                'summaries' => ['available' => true, 'model' => 'gpt-4o-mini'],
            ],
            $this->json()->from($user),
        );
    }

    private function activate(User $user, string $name, string $model): void
    {
        $active = AiProviderSettingsFactory::build($user, $name);
        $active->chooseModel(new ModelDescriptor($model, null), new \DateTimeImmutable('2026-08-09T09:05:00Z'));
        $this->entityManager->persist($active);
        $user->setActiveAiProviderSettings($active);
        $this->entityManager->flush();
    }

    private function json(): ActiveAiJson
    {
        $summarySettings = self::getContainer()->get(SummarySettingsProvider::class);
        self::assertInstanceOf(SummarySettingsProvider::class, $summarySettings);

        return new ActiveAiJson(RecommendationCapabilitiesJsons::ofTheKind(), $summarySettings);
    }

    private function user(): User
    {
        $user = new User('reader@example.test', new \DateTimeImmutable('2026-08-09 09:00:00'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
