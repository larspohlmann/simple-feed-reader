<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Ai\Support;

use App\Entity\AiProviderSettings;
use App\Entity\ModelDescriptor;
use App\Entity\User;
use App\Enum\ScoringProtocol;
use App\Service\Curation\Ai\Support\AiReadiness;
use App\Tests\Support\AiProviderSettingsFactory;
use PHPUnit\Framework\TestCase;

final class AiReadinessTest extends TestCase
{
    public function testARowWithoutAModelIsNotReady(): void
    {
        self::assertFalse(AiReadiness::isReady($this->settings(null)));
    }

    public function testARowWithAModelIsReady(): void
    {
        self::assertTrue(AiReadiness::isReady($this->settings('gpt-4o')));
    }

    public function testNoRowIsNotReady(): void
    {
        self::assertFalse(AiReadiness::isReady(null));
    }

    public function testAReadyLlmCanWriteText(): void
    {
        self::assertTrue(AiReadiness::isReadyToWriteText($this->settings('gpt-4o')));
    }

    public function testAnLlmWithoutAModelCannotWriteText(): void
    {
        self::assertFalse(AiReadiness::isReadyToWriteText($this->settings(null)));
    }

    public function testAReadyScoringModelCannotWriteText(): void
    {
        $settings = $this->settings(null);
        $settings->chooseModel(
            new ModelDescriptor('jev-latest', 32768, ScoringProtocol::SystemOne),
            new \DateTimeImmutable('2026-08-06 10:00:00'),
        );

        self::assertFalse(AiReadiness::isReadyToWriteText($settings));
    }

    private function settings(?string $model): AiProviderSettings
    {
        $settings = AiProviderSettingsFactory::build(
            new User('readiness@example.test', new \DateTimeImmutable('2026-08-06 09:00:00')),
        );

        if (null !== $model) {
            $settings->chooseModel(new ModelDescriptor($model, null), new \DateTimeImmutable('2026-08-06 10:00:00'));
        }

        return $settings;
    }
}
