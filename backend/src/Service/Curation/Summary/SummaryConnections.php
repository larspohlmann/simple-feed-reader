<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary;

use App\Entity\AiProviderSettings;
use App\Entity\SummarySettings;
use App\Entity\User;
use App\Enum\RecommendationEngineKind;
use App\Service\Curation\Ai\ConnectionPicks;
use App\Service\Curation\Ai\Exception\ConfigurationNotFoundException;
use App\Service\Curation\Ai\Exception\ConnectionPickRejectedException;
use App\Service\Curation\Ai\Support\AiReadiness;
use App\Service\Curation\Summary\Exception\SummaryConnectionRejectedException;

/** Which saved connection writes the account's summaries; the on/off switch does not change the answer. */
final readonly class SummaryConnections
{
    public const string REJECTION = 'Only a ready LLM connection can write summaries.';

    public function __construct(private ConnectionPicks $connectionPicks)
    {
    }

    public function findUsableConnectionGiven(User $user, ?SummarySettings $storedSettings): ?AiProviderSettings
    {
        return $this->connectionPicks->findUsableConnectionGiven(
            $user,
            $storedSettings?->getSummaryConnection(),
            $this->canWriteText(...),
        );
    }

    /**
     * @throws ConfigurationNotFoundException when the connection is not this account's
     * @throws SummaryConnectionRejectedException when it cannot write text
     */
    public function requireAllowedPickIfSet(
        User $user,
        ?SummarySettings $storedSettings,
        ?int $connectionId,
    ): ?AiProviderSettings {
        try {
            return $this->connectionPicks->requireAllowedPickIfSet(
                $user,
                $connectionId,
                $storedSettings?->getSummaryConnection(),
                $this->canWriteText(...),
            );
        } catch (ConnectionPickRejectedException $exception) {
            throw new SummaryConnectionRejectedException(self::REJECTION, previous: $exception);
        }
    }

    public function canWriteText(AiProviderSettings $connection): bool
    {
        return AiReadiness::isReady($connection) && RecommendationEngineKind::Llm === $connection->getModelKind();
    }

    /** @return list<AiProviderSettings> */
    public function findCandidates(User $user): array
    {
        return $this->connectionPicks->findCandidates($user, $this->canWriteText(...));
    }
}
