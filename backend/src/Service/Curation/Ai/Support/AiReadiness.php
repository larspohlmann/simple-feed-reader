<?php

declare(strict_types=1);

namespace App\Service\Curation\Ai\Support;

use App\Entity\AiProviderSettings;
use App\Enum\RecommendationEngineKind;

final readonly class AiReadiness
{
    /**
     * No verifiedAt check: chooseModel() is the model's only writer and stamps
     * verifiedAt; replaceConnection() clears the model.
     */
    public static function isReady(?AiProviderSettings $settings): bool
    {
        return null !== $settings && $settings->hasModel();
    }

    public static function isReadyToWriteText(AiProviderSettings $connection): bool
    {
        return self::isReady($connection) && RecommendationEngineKind::Llm === $connection->getModelKind();
    }

    private function __construct()
    {
    }
}
