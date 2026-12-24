<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Entity\User;
use App\Repository\FeedRepository;
use App\Repository\RuleCandidateRepository;
use App\Service\Identity\Account\AccountSettings;
use App\Service\Library\Label\LabelEditor;
use App\Service\Library\Label\LabelOrdering;
use App\Service\Library\Rule\Factory\RuleFactory;
use App\Service\Library\Search\SavedSearchSlug;
use App\Service\Operations\Backup\Factory\RestoredFoundationFactory;
use App\Service\Operations\Backup\Model\RestoreResultModel;
use App\Service\Operations\Backup\Pass\RestoreLoadPass;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Pass 2 of the restore: the second read of the same bytes, now writing rows. It assumes AccountReset has just run
 * and removes nothing; the per-run state lives on the RestoreLoadPass built for each call.
 */
final readonly class RestoreLoader
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private BackupReader $reader,
        private FeedRepository $feeds,
        private SavedSearchSlug $savedSearchSlug,
        private RestoredFoundationFactory $foundationFactory,
        private AccountSettings $accountSettings,
        private LabelOrdering $labelOrdering,
        private LabelEditor $labelEditor,
        private RuleFactory $ruleFactory,
        private RuleCandidateRepository $ruleCandidates,
    ) {
    }

    public function load(User $user, string $gzipBytes): RestoreResultModel
    {
        $pass = new RestoreLoadPass(
            $this->entityManager,
            $this->feeds,
            $this->savedSearchSlug,
            $this->foundationFactory,
            $this->accountSettings->loadSettings($user),
            $this->labelOrdering,
            $this->labelEditor,
            $this->ruleFactory,
            $this->ruleCandidates,
        );

        return $pass->run($user, $this->reader->read($gzipBytes, $user->requireId()));
    }
}
