<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Operations\Backup\Model\AccountNetworkSwitchesModel;
use App\Service\Operations\Backup\Model\ReadingSettingsLineModel;
use App\Service\Sourcing\FeedDirectory\Model\FeedDirectoryScopeModel;

/**
 * The account's own settings, exactly once per backup.
 */
final readonly class AccountLine implements BackupLineInterface
{
    /**
     * @param list<string> $hiddenShareTargets
     * @param list<MutedTermDefinitionModel> $mutedTerms
     */
    public function __construct(
        public string $locale,
        public ReadingSettingsLineModel $reading,
        public bool $sharingEnabled,
        public array $hiddenShareTargets,
        public bool $rememberShares,
        public FeedDirectoryScopeModel $feedDirectoryScope,
        public AccountNetworkSwitchesModel $networks,
        public array $mutedTerms,
    ) {
    }
}
