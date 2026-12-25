<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ArticleSummary;
use App\Entity\EntryLabel;
use App\Entity\EntryLabelRemoval;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\EpubExport;
use App\Entity\KnownSocialCollection;
use App\Entity\Label;
use App\Entity\MutedEntry;
use App\Entity\NetworkExclusion;
use App\Entity\OpenedPage;
use App\Entity\PrivateFeedSyncChange;
use App\Entity\ProfileRun;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Entity\RecommendationRunLog;
use App\Entity\RecommendationSettings;
use App\Entity\Rule;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchNetworkInclusion;
use App\Entity\SocialAccount;
use App\Entity\StoryAiRun;
use App\Entity\StorySettings;
use App\Entity\Subscription;
use App\Entity\SummaryRun;
use App\Entity\SummarySettings;
use App\Entity\Tag;
use App\Entity\TrendingSnapshot;
use App\Entity\TrendingStory;
use App\Entity\TrendingStoryFollow;
use App\Entity\TrendingStoryHide;
use App\Entity\User;
use App\Entity\YourStreamEntry;
use App\Entity\YourStreamSettings;
use App\Entity\YourStreamState;
use App\Entity\YourStreamWord;
use App\Enum\RunLogOwner;
use Doctrine\ORM\EntityManagerInterface;

/** Bulk DELETEs of everything a user owns; they bypass the identity map, so the caller must clear() it. */
final readonly class AccountWipeRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RecommendationRunLogRepository $logs,
    ) {
    }

    public function deleteRecommendationData(User $user): void
    {
        // Redundant with the run FK's ON DELETE CASCADE on purpose: the wipe's scope stays readable in one place.
        foreach ([RecommendationItem::class, RecommendationRunLog::class] as $childClass) {
            $this->entityManager->createQuery(sprintf(
                'DELETE FROM %s c WHERE IDENTITY(c.run) IN (SELECT r.id FROM %s r WHERE r.user = :user)',
                $childClass,
                RecommendationRun::class,
            ))->setParameter('user', $user)->execute();
        }
        $this->logs->deleteForUserOutside($user, RunLogOwner::StoryAiRun, []);
        $this->logs->deleteForUserOutside($user, RunLogOwner::SummaryRun, []);
        $this->deleteByUser(RecommendationRun::class, $user);
        $this->deleteByUser(StoryAiRun::class, $user);
        $this->deleteByUser(SummaryRun::class, $user);
        $this->deleteByUser(ProfileRun::class, $user);
        $this->deleteByUser(YourStreamEntry::class, $user);
        $this->deleteByUser(YourStreamWord::class, $user);
        $this->deleteByUser(YourStreamSettings::class, $user);
        $this->deleteByUser(YourStreamState::class, $user);
        $this->deleteByUser(RecommendationSettings::class, $user);
        $this->deleteByUser(StorySettings::class, $user);
        $this->deleteByUser(SummarySettings::class, $user);
    }

    public function deleteOwnedRows(User $user): void
    {
        $this->deleteByUser(EntryState::class, $user);
        $this->deleteByUser(EntryShare::class, $user);
        $this->deleteByUser(MutedEntry::class, $user);
        $this->deleteByUser(Rule::class, $user);
        // The labels themselves stay, the default one included: a restore resolves the file's names onto them.
        $this->deleteByLabelOwner(EntryLabel::class, $user);
        $this->deleteByLabelOwner(EntryLabelRemoval::class, $user);
        $this->deleteByUser(TrendingStoryFollow::class, $user);
        $this->deleteByUser(TrendingStoryHide::class, $user);
        // Members, placements, follows and hides of these stories die through story_id's CASCADE.
        $this->deleteByUser(TrendingStory::class, $user);
        $this->deleteByUser(TrendingSnapshot::class, $user);
        // subscription_tag rows die with their subscription and tag through both join columns' ON DELETE CASCADE.
        $this->deleteByUser(Subscription::class, $user);
        $this->deleteByUser(Tag::class, $user);
        $this->deleteByUser(SavedSearch::class, $user);
        $this->deleteByUser(SavedSearchNetworkInclusion::class, $user);
        $this->deleteByUser(NetworkExclusion::class, $user);
        $this->deleteByUser(ArticleSummary::class, $user);
        $this->deleteByUser(OpenedPage::class, $user);
        $this->deleteByUser(EpubExport::class, $user);
    }

    /** Leaves each account's sync stamp: only a kind not yet synced takes a baseline, which adds nothing back. */
    public function deletePrivateFeedSyncMemory(User $user): void
    {
        foreach ([KnownSocialCollection::class, PrivateFeedSyncChange::class] as $memoryClass) {
            $this->entityManager->createQuery(sprintf(
                'DELETE FROM %s m WHERE IDENTITY(m.socialAccount) IN (SELECT a.id FROM %s a WHERE a.user = :user)',
                $memoryClass,
                SocialAccount::class,
            ))->setParameter('user', $user)->execute();
        }
    }

    /** @param class-string $entityClass */
    private function deleteByLabelOwner(string $entityClass, User $user): void
    {
        $this->entityManager->createQuery(sprintf(
            'DELETE FROM %s x WHERE x.label IN (SELECT label.id FROM %s label WHERE label.user = :user)',
            $entityClass,
            Label::class,
        ))->setParameter('user', $user)->execute();
    }

    /** @param class-string $entityClass */
    private function deleteByUser(string $entityClass, User $user): void
    {
        $this->entityManager->createQuery(sprintf('DELETE FROM %s x WHERE x.user = :user', $entityClass))
            ->setParameter('user', $user)
            ->execute();
    }
}
