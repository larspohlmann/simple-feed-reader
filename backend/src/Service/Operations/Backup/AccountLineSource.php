<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\MutedTermRepository;
use App\Repository\NetworkExclusionRepository;
use App\Repository\SavedSearchNetworkInclusionRepository;
use App\Service\Identity\Account\AccountSettings;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Operations\Backup\Dto\BackupLine\AccountLine;
use App\Service\Operations\Backup\Model\AccountNetworkSwitchesModel;
use App\Service\Operations\Backup\Model\MutedTermLineModel;
use App\Service\Operations\Backup\Model\ReadingSettingsLineModel;
use App\Service\Social\Social\ExportedFeeds;
use App\Service\Social\Social\Model\ExportedSubscriptionModel;
use App\Service\Social\Social\Support\SocialFeedUrl;
use App\Service\Sourcing\FeedDirectory\Model\FeedDirectoryScopeModel;

final readonly class AccountLineSource
{
    public function __construct(
        private AccountSettings $accountSettings,
        private SavedSearchNetworkInclusionRepository $includedNetworks,
        private NetworkExclusionRepository $excludedNetworks,
        private MutedTermRepository $mutedTerms,
        private ExportedFeeds $exportedFeeds,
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
            mutedTerms: array_map($this->buildMutedTerm(...), $this->mutedTerms->findForUser($userId)),
        ));
    }

    private function buildMutedTerm(MutedTerm $term): MutedTermLineModel
    {
        return new MutedTermLineModel(
            new MutedTermDefinitionModel($term->getKind(), $term->getTerm()),
            $term->isForAllFeeds() ? null : $this->collectFeedUrls($term->getSubscriptions()),
        );
    }

    /**
     * @param list<Subscription> $subscriptions
     *
     * @return list<string> as their own lines name them; a private feed has no line
     */
    private function collectFeedUrls(array $subscriptions): array
    {
        $feedUrls = array_map(
            static fn (ExportedSubscriptionModel $exported): string => $exported->feedUrl,
            $this->exportedFeeds->buildExportsWithoutRepeats($subscriptions),
        );

        return array_values(array_filter(
            $feedUrls,
            static fn (string $feedUrl): bool => !SocialFeedUrl::isPrivate($feedUrl),
        ));
    }
}
