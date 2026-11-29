<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Entity\Label;
use App\Entity\SavedSearch;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\SubscriptionSet;
use App\Repository\LabelRepository;
use App\Repository\NetworkExclusionRepository;
use App\Repository\SavedSearchNetworkInclusionRepository;
use App\Repository\SavedSearchRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TagRepository;
use App\Service\Identity\Account\AccountSettings;
use App\Service\Library\Tag\Pass\TagTree;
use App\Service\Operations\Backup\Dto\AccountLine;
use App\Service\Operations\Backup\Dto\BackupHeader;
use App\Service\Operations\Backup\Dto\FeedLine;
use App\Service\Operations\Backup\Dto\FooterLine;
use App\Service\Operations\Backup\Dto\LabelLine;
use App\Service\Operations\Backup\Dto\SavedSearchLine;
use App\Service\Operations\Backup\Dto\SubscriptionLine;
use App\Service\Operations\Backup\Dto\TagLine;
use App\Service\Operations\Backup\Factory\BackupPartWalkFactory;
use App\Service\Operations\Backup\Model\AccountNetworkSwitchesModel;
use App\Service\Operations\Backup\Model\BackupPartModel;
use App\Service\Operations\Backup\Model\BackupProvenanceModel;
use App\Service\Operations\Backup\Model\FoundationSnapshotModel;
use App\Service\Operations\Backup\Pass\BackupPartWalk;
use App\Service\Social\Social\ExportedFeeds;
use App\Service\Social\Social\Model\ExportedSubscriptionModel;
use Psr\Clock\ClockInterface;

/**
 * One account as gzipped backup parts: every entry part first, then the foundation, whose header needs their count
 * and totals. Its lines are captured before the entry walk clear()s the entity manager, so both name the same feeds.
 */
final readonly class AccountBackupExporter
{
    public function __construct(
        private AccountSettings $accountSettings,
        private TagRepository $tags,
        private LabelRepository $labels,
        private SavedSearchRepository $savedSearches,
        private SavedSearchNetworkInclusionRepository $includedNetworks,
        private NetworkExclusionRepository $excludedNetworks,
        private SubscriptionRepository $subscriptions,
        private BackupPartWalkFactory $walkFactory,
        private ClockInterface $clock,
        private ExportedFeeds $exportedFeeds,
    ) {
    }

    /**
     * @return \Generator<int, BackupPartModel>
     */
    public function parts(User $user, ?string $sourceUrl): \Generator
    {
        $userId = $user->requireId();
        $provenance = $this->buildProvenance($user, $sourceUrl);
        $foundation = $this->foundationSnapshot($user);
        $walk = $this->walkFactory->create($provenance, $userId);

        yield from $walk->entryParts($foundation->feedUrlsByFeedId);
        yield $this->foundation($foundation, $provenance, $walk);
    }

    private function buildProvenance(User $user, ?string $sourceUrl): BackupProvenanceModel
    {
        return new BackupProvenanceModel(
            backupId: bin2hex(random_bytes(8)),
            createdAt: $this->clock->now(),
            sourceUrl: $sourceUrl,
            sourceEmail: $user->getEmail(),
        );
    }

    private function foundationSnapshot(User $user): FoundationSnapshotModel
    {
        $userId = $user->requireId();
        $subscriptions = $this->exportedFeeds->buildExportsWithoutRepeats(
            $this->subscriptions->findForUserWithTags($userId, SubscriptionSet::Backup),
        );
        $feedsById = self::feedsById($subscriptions);

        return new FoundationSnapshotModel(
            AccountLine::fromAccount(
                $user,
                $this->accountSettings->loadSettings($user),
                $this->loadNetworkSwitches($userId),
            )->toBackupLine(),
            array_map(
                static fn (Tag $tag): string => TagLine::fromTag($tag)->toBackupLine(),
                self::parentsFirst($this->tags->findForUser($userId)),
            ),
            array_map(
                static fn (Label $label): string => LabelLine::fromLabel($label)->toBackupLine(),
                $this->labels->findForUser($userId),
            ),
            array_map(
                static fn (SavedSearch $savedSearch): string => SavedSearchLine::fromSavedSearch($savedSearch)
                    ->toBackupLine(),
                $this->savedSearches->findForUser($userId),
            ),
            array_map(
                static fn (ExportedSubscriptionModel $exported): string => FeedLine::fromSubscription($exported)
                    ->toBackupLine(),
                array_values($feedsById),
            ),
            array_map(
                static fn (ExportedSubscriptionModel $exported): string => SubscriptionLine::fromSubscription($exported)
                    ->toBackupLine(),
                $subscriptions,
            ),
            array_map(static fn (ExportedSubscriptionModel $exported): string => $exported->feedUrl, $feedsById),
        );
    }

    private function loadNetworkSwitches(int $userId): AccountNetworkSwitchesModel
    {
        return new AccountNetworkSwitchesModel(
            $this->includedNetworks->findIncludedNetworks($userId),
            $this->excludedNetworks->excludedNetworksBySurface($userId),
        );
    }

    private function foundation(
        FoundationSnapshotModel $snapshot,
        BackupProvenanceModel $provenance,
        BackupPartWalk $walk,
    ): BackupPartModel {
        $header = BackupHeader::foundation($provenance, $walk->partsWritten() + 1, $walk->totals())->toBackupLine();

        return $snapshot->part($header, FooterLine::fromCounts($snapshot->counts())->toBackupLine());
    }

    /**
     * @param list<ExportedSubscriptionModel> $subscriptions
     *
     * @return array<int, ExportedSubscriptionModel> one subscription per exported feed, by the feed's id
     */
    private static function feedsById(array $subscriptions): array
    {
        $feeds = [];
        foreach ($subscriptions as $exported) {
            $feedId = $exported->subscription->getFeed()->getId();
            if (null !== $feedId) {
                $feeds[$feedId] = $exported;
            }
        }

        return $feeds;
    }

    /**
     * A child names its parent, and the restore resolves names in file order.
     *
     * @param list<Tag> $tags
     *
     * @return list<Tag>
     */
    private static function parentsFirst(array $tags): array
    {
        $tree = TagTree::fromTags($tags);
        usort($tags, static fn (Tag $left, Tag $right): int => $tree->computeDepth($left->requireId())
            <=> $tree->computeDepth($right->requireId()));

        return $tags;
    }
}
