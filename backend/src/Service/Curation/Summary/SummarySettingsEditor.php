<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary;

use App\Entity\SummarySettings;
use App\Entity\User;
use App\Repository\SummarySettingsRepository;
use App\Service\Curation\Ai\Exception\ConfigurationNotFoundException;
use App\Service\Curation\Summary\Exception\SummaryConnectionRejectedException;
use App\Service\Curation\Summary\Model\SummarySettingsChangeModel;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SummarySettingsEditor
{
    public function __construct(
        private SummaryConnections $connections,
        private SummarySettingsRepository $summarySettings,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws ConfigurationNotFoundException when the connection is not this account's
     * @throws SummaryConnectionRejectedException when it cannot write text
     */
    public function save(User $user, SummarySettingsChangeModel $change): void
    {
        $storedSettings = $this->summarySettings->findForUser($user);
        $connection = $this->connections->requireAllowedPickIfSet($user, $storedSettings, $change->connectionId);

        if (null === $storedSettings) {
            $storedSettings = new SummarySettings($user);
            $this->entityManager->persist($storedSettings);
        }
        $storedSettings->update($connection, $change->enabled);
        $this->entityManager->flush();
    }
}
