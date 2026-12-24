<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Entity\Label;
use App\Entity\SavedSearch;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\SubscriptionSet;
use App\Repository\LabelRepository;
use App\Repository\SavedSearchRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TagRepository;
use App\Service\Library\Tag\Pass\TagTree;
use App\Service\Operations\Backup\Dto\BackupLine\BackupHeader;
use App\Service\Operations\Backup\Dto\BackupLine\FeedLine;
use App\Service\Operations\Backup\Dto\BackupLine\FooterLine;
use App\Service\Operations\Backup\Dto\BackupLine\LabelLine;
use App\Service\Operations\Backup\Dto\BackupLine\SavedSearchLine;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionLine;
use App\Service\Operations\Backup\Dto\BackupLine\TagLine;
use App\Service\Operations\Backup\Factory\BackupPartWalkFactory;
use App\Service\Operations\Backup\Model\BackedUpFeedModel;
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
        private AccountLineSource $accountLineSource,
        private TagRepository $tags,
        private LabelRepository $labels,
        private SavedSearchRepository $savedSearches,
        private SubscriptionRepository $subscriptions,
        private BackupPartWalkFactory $walkFactory,
        private ClockInterface $clock,
        private ExportedFeeds $exportedFeeds,
        private BackupLineSerializer $lines,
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

        yield from $walk->entryParts($foundation->feedsById);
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
            $this->accountLineSource->buildAccountLine($user),
            array_map(
                fn (Tag $tag): string => $this->lines->formatLine(TagLine::fromTag($tag)),
                self::parentsFirst($this->tags->findForUser($userId)),
            ),
            array_map(
                fn (Label $label): string => $this->lines->formatLine(LabelLine::fromLabel($label)),
                $this->labels->findForUser($userId),
            ),
            array_map(
                fn (SavedSearch $savedSearch): string => $this->lines->formatLine(
                    SavedSearchLine::fromSavedSearch($savedSearch),
                ),
                $this->savedSearches->findForUser($userId),
            ),
            array_map(
                fn (ExportedSubscriptionModel $exported): string => $this->lines->formatLine(
                    FeedLine::fromSubscription($exported),
                ),
                array_values($feedsById),
            ),
            array_map(
                fn (ExportedSubscriptionModel $exported): string => $this->lines->formatLine(
                    SubscriptionLine::fromSubscription($exported),
                ),
                $subscriptions,
            ),
            array_map(
                static fn (ExportedSubscriptionModel $exported): BackedUpFeedModel => new BackedUpFeedModel(
                    $exported->feedUrl,
                    $exported->subscription->getMarkedReadUntil(),
                ),
                $feedsById,
            ),
        );
    }

    private function foundation(
        FoundationSnapshotModel $snapshot,
        BackupProvenanceModel $provenance,
        BackupPartWalk $walk,
    ): BackupPartModel {
        $header = BackupHeader::foundation($provenance, $walk->partsWritten() + 1, $walk->totals());

        return $snapshot->part(
            $this->lines->formatLine($header),
            $this->lines->formatLine(FooterLine::fromCounts($snapshot->counts())),
        );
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
