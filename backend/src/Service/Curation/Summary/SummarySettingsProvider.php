<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary;

use App\Entity\AiProviderSettings;
use App\Entity\SummarySettings;
use App\Entity\User;
use App\Repository\SummarySettingsRepository;
use App\Service\Curation\Summary\Model\SummarySettingsModel;

final readonly class SummarySettingsProvider
{
    public function __construct(
        private SummarySettingsRepository $summarySettings,
        private SummaryConnections $connections,
    ) {
    }

    public function forUser(User $user): SummarySettingsModel
    {
        $storedSettings = $this->summarySettings->findForUser($user);

        return new SummarySettingsModel(
            self::isEnabled($storedSettings),
            $storedSettings?->getSummaryConnection(),
            $this->connections->findUsableConnectionGiven($user, $storedSettings),
            $this->connections->findCandidates($user),
        );
    }

    /** The connection that writes the user's summaries; null while summaries are off or none can write. */
    public function findWritingConnection(User $user): ?AiProviderSettings
    {
        $storedSettings = $this->summarySettings->findForUser($user);

        return self::isEnabled($storedSettings)
            ? $this->connections->findUsableConnectionGiven($user, $storedSettings)
            : null;
    }

    private static function isEnabled(?SummarySettings $storedSettings): bool
    {
        return $storedSettings?->isEnabled() ?? SummarySettings::DEFAULT_ENABLED;
    }
}
