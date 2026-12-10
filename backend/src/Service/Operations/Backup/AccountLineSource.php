<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Entity\MutedTerm;
use App\Entity\User;
use App\Repository\MutedTermRepository;
use App\Repository\NetworkExclusionRepository;
use App\Repository\SavedSearchNetworkInclusionRepository;
use App\Service\Identity\Account\AccountSettings;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Operations\Backup\Dto\BackupLine\AccountLine;
use App\Service\Operations\Backup\Model\AccountNetworkSwitchesModel;
use App\Service\Operations\Backup\Model\ReadingSettingsLineModel;
use App\Service\Sourcing\FeedDirectory\Model\FeedDirectoryScopeModel;

final readonly class AccountLineSource
{
    public function __construct(
        private AccountSettings $accountSettings,
        private SavedSearchNetworkInclusionRepository $includedNetworks,
        private NetworkExclusionRepository $excludedNetworks,
        private MutedTermRepository $mutedTerms,
        private BackupLineSerializer $lines,
    ) {
    }

    public function buildAccountLine(User $user): string
    {
        $userId = $user->requireId();
        $settings = $this->accountSettings->loadSettings($user);

        return $this->lines->formatLine(new AccountLine(
            locale: $user->getLocale(),
            reading: ReadingSettingsLineModel::fromSettings($settings->reading),
            sharingEnabled: $settings->sharing->isEnabled(),
            hiddenShareTargets: $settings->sharing->getHiddenTargets(),
            rememberShares: $settings->sharing->isRememberingShares(),
            feedDirectoryScope: new FeedDirectoryScopeModel(
                $settings->feedDirectoryScope->getCountries(),
                $settings->feedDirectoryScope->getLanguages(),
            ),
            networks: new AccountNetworkSwitchesModel(
                $this->includedNetworks->findIncludedNetworks($userId),
                $this->excludedNetworks->excludedNetworksBySurface($userId),
            ),
            mutedTerms: array_map(
                static fn (MutedTerm $term): MutedTermDefinitionModel => new MutedTermDefinitionModel(
                    $term->getKind(),
                    $term->getTerm(),
                ),
                $this->mutedTerms->findForUser($userId),
            ),
        ));
    }
}
