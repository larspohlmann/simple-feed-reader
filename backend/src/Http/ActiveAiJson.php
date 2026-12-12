<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\User;
use App\Service\Curation\Ai\Support\AiReadiness;
use App\Service\Curation\Summary\SummarySettingsProvider;

/** The `ai` block of /api/me: the active connection's readiness, model and engine capabilities, plus whether summaries can be written. */
final readonly class ActiveAiJson
{
    public function __construct(
        private RecommendationCapabilitiesJson $capabilities,
        private SummarySettingsProvider $summarySettings,
    ) {
    }

    /**
     * @return array{
     *     ready: bool,
     *     model: ?string,
     *     capabilities: array{reasons: bool, prompt: bool, profile: string, tuningFields: list<string>}|null,
     *     summaries: array{available: bool, model: ?string},
     * }
     */
    public function from(User $user): array
    {
        $connection = $user->getActiveAiProviderSettings();
        $summaryConnection = $this->summarySettings->findWritingConnection($user);

        return [
            'ready' => AiReadiness::isReady($connection),
            'model' => $connection?->getModel(),
            'capabilities' => null === $connection ? null : $this->capabilities->from($connection),
            'summaries' => ['available' => null !== $summaryConnection, 'model' => $summaryConnection?->getModel()],
        ];
    }
}
