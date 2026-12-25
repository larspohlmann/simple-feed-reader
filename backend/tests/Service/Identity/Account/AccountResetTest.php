<?php

declare(strict_types=1);

namespace App\Tests\Service\Identity\Account;

use App\Entity\ArticleSummary;
use App\Entity\Entry;
use App\Entity\EntryLabelRemoval;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\KnownSocialCollection;
use App\Entity\MutedEntry;
use App\Entity\PrivateFeedSyncChange;
use App\Entity\ProfileRun;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationPoolLimits;
use App\Entity\RecommendationRun;
use App\Entity\RecommendationRunLog;
use App\Entity\RecommendationSettings;
use App\Entity\RecommendationSettingsValues;
use App\Entity\Rule;
use App\Entity\SavedSearch;
use App\Entity\SocialAccount;
use App\Entity\StoryAiRun;
use App\Entity\StorySettings;
use App\Entity\Subscription;
use App\Entity\SubscriptionTag;
use App\Entity\SummaryRun;
use App\Entity\SummarySettings;
use App\Entity\SummaryTarget;
use App\Entity\Tag;
use App\Entity\TrendingSnapshot;
use App\Entity\TrendingStory;
use App\Entity\TrendingStoryEntry;
use App\Entity\TrendingStoryFollow;
use App\Entity\TrendingStoryHide;
use App\Entity\User;
use App\Entity\YourStreamEntry;
use App\Entity\YourStreamSettings;
use App\Entity\YourStreamState;
use App\Entity\YourStreamTuning;
use App\Entity\YourStreamWord;
use App\Enum\CallPhase;
use App\Enum\FeedLanguage;
use App\Enum\PrivateFeedSyncReason;
use App\Enum\ProfileRunTrigger;
use App\Enum\RecommendationBatchSize;
use App\Enum\RuleConditionKind;
use App\Enum\SocialFeedKind;
use App\Enum\StoryAiTask;
use App\Enum\SummarySource;
use App\Enum\TrendingWindow;
use App\Enum\YourStreamPrecision;
use App\Repository\AccountWipeRepository;
use App\Repository\ReadingSettingsRepository;
use App\Service\Identity\Account\AccountReset;
use App\Service\Library\EpubExport\EpubExportFiles;
use App\Tests\DbTestCase;
use App\Tests\Support\LeavesEpubFiles;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\OpenedPages;
use App\Tests\Support\RefusesEpubRemovals;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\StoredUserSettings;
use App\Tests\Support\TrendingFixtures;
use Symfony\Component\Filesystem\Exception\IOException;

final class AccountResetTest extends DbTestCase
{
    use LeavesEpubFiles;
    use MutesEntries;
    use NamesLabels;
    use RefusesEpubRemovals;
    use SeedsUsers;

    private const string LAST_CHECKED_AT = '2026-10-17 11:00:00';

    private function reset(): AccountReset
    {
        $service = self::getContainer()->get(AccountReset::class);
        self::assertInstanceOf(AccountReset::class, $service);

        return $service;
    }

    /** @return array{0: User, 1: Feed, 2: Entry, 3: RecommendationRun, 4: ProfileRun} */
    private function seedAccount(string $email): array
    {
        $user = $this->user($email);
        $feed = new Feed('https://reset.example/' . $email);
        $this->entityManager->persist($feed);
        $tag = new Tag($user, 'Mine');
        $this->entityManager->persist($tag);
        $this->entityManager->persist(new SavedSearch($user, 'mine', false));
        $subscription = new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $subscription->addTag($tag);
        $this->entityManager->persist($subscription);
        $entry = new Entry(
            $feed,
            'g-' . $email,
            null,
            'A',
            new \DateTimeImmutable('2026-08-01T00:00:00Z'),
            new \DateTimeImmutable('2026-08-01T00:00:00Z'),
        );
        $this->entityManager->persist($entry);
        $this->entityManager->persist(new EntryState($user, $entry));
        StoredUserSettings::reading($this->entityManager, $user)->setScrapeFallbackEnabled(true);
        $settings = new RecommendationSettings($user);
        $settings->update(new RecommendationSettingsValues(
            guidancePrompt: 'be nice',
            favoritesCap: 1,
            poolLimits: new RecommendationPoolLimits(10, 7, 3),
            contextWindow: null,
            batchSize: RecommendationBatchSize::Medium,
            debugEnabled: false,
        ));
        $this->entityManager->persist($settings);
        $run = new RecommendationRun($user, new \DateTimeImmutable('2026-08-05T00:00:00Z'));
        $this->entityManager->persist($run);
        $this->entityManager->persist(new RecommendationItem($run, $entry, 0, 'because'));
        $this->entityManager->persist(RecommendationRunLog::forRun(
            $run,
            CallPhase::Batch,
            0,
            1,
            '{}',
            new \DateTimeImmutable('2026-08-05T00:00:00Z'),
        ));
        $profileRun = new ProfileRun(
            $user,
            ProfileRunTrigger::Scheduled,
            new \DateTimeImmutable('2026-08-05T00:00:00Z'),
        );
        $this->entityManager->persist($profileRun);
        $this->entityManager->persist(
            RecommendationRunLog::forProfileRun($profileRun, 1, '{}', new \DateTimeImmutable('2026-08-05T00:00:00Z')),
        );
        $this->entityManager->flush();

        return [$user, $feed, $entry, $run, $profileRun];
    }

    private function seedSyncedAccount(string $email): SocialAccount
    {
        $account = SocialAccounts::blueskyOf($this->user($email));
        $this->entityManager->persist($account);
        $account->recordSync(new \DateTimeImmutable(self::LAST_CHECKED_AT));
        $listId = 'at://did:plc:alice/app.bsky.graph.list/news';
        $this->entityManager->persist(new KnownSocialCollection($account, SocialFeedKind::UserList, $listId));
        $this->entityManager->persist(new PrivateFeedSyncChange(
            $account,
            SocialFeedKind::UserList,
            $listId,
            'News',
            PrivateFeedSyncReason::Saved,
            new \DateTimeImmutable(self::LAST_CHECKED_AT),
        ));
        $this->entityManager->flush();

        return $account;
    }

    public function testForgetsWhatThePrivateFeedSyncRememberedButKeepsWhenItLastCompleted(): void
    {
        $account = $this->seedSyncedAccount('reset-sync-memory@example.com');
        $bystander = $this->seedSyncedAccount('reset-sync-bystander@example.com');
        $accountId = $account->requireId();
        $bystanderId = $bystander->requireId();

        $this->reset()->reset($account->getUser());

        $this->entityManager->clear();
        $known = $this->entityManager->getRepository(KnownSocialCollection::class);
        $changes = $this->entityManager->getRepository(PrivateFeedSyncChange::class);
        self::assertSame([], $known->findBy(['socialAccount' => $accountId]));
        self::assertSame([], $changes->findBy(['socialAccount' => $accountId]));
        self::assertCount(1, $known->findBy(['socialAccount' => $bystanderId]));
        self::assertCount(1, $changes->findBy(['socialAccount' => $bystanderId]));
        $kept = $this->entityManager->find(SocialAccount::class, $accountId);
        self::assertInstanceOf(SocialAccount::class, $kept);
        self::assertSame(self::LAST_CHECKED_AT, $kept->getLastCheckedAt()?->format('Y-m-d H:i:s'));
        self::assertSame([], $kept->getKindsNotYetSynced());
    }

    public function testWipesEverythingTheUserOwns(): void
    {
        [$user, , $entry, $run, $profileRun] = $this->seedAccount('reset-wipes@example.com');
        $userId = $user->requireId();
        $story = (new TrendingFixtures($this->entityManager))
            ->storyOf($user, TrendingWindow::Day, '2031-05-14 10:00:00', $entry);
        $this->entityManager->persist(new TrendingSnapshot(
            $user,
            TrendingWindow::Day,
            new \DateTimeImmutable('2031-05-14 11:00:00'),
            1,
            1,
            1,
            10,
            1024,
        ));
        $this->entityManager->persist(
            new TrendingStoryFollow($user, $story, new \DateTimeImmutable('2031-05-14 12:00:00')),
        );
        $this->entityManager->persist(
            new TrendingStoryHide($user, $story, new \DateTimeImmutable('2031-05-14 12:00:00')),
        );
        $this->entityManager->flush();
        $runId = $run->requireId();
        $profileRunId = $profileRun->requireId();

        $this->reset()->reset($user);

        // Bulk DQL bypasses the identity map: clear before every "is gone" assertion, or find() serves the stale row.
        $this->entityManager->clear();
        self::assertSame([], $this->entityManager->getRepository(Subscription::class)->findBy(['user' => $userId]));
        self::assertSame([], $this->entityManager->getRepository(Tag::class)->findBy(['user' => $userId]));
        self::assertSame([], $this->entityManager->getRepository(SavedSearch::class)->findBy(['user' => $userId]));
        self::assertSame([], $this->entityManager->getRepository(EntryState::class)->findBy(['user' => $userId]));
        self::assertSame([], $this->entityManager->getRepository(TrendingStory::class)->findBy(['user' => $userId]));
        self::assertSame(
            [],
            $this->entityManager->getRepository(TrendingSnapshot::class)->findBy(['user' => $userId]),
        );
        self::assertSame([], $this->entityManager->getRepository(TrendingStoryEntry::class)->findAll());
        self::assertSame(
            [],
            $this->entityManager->getRepository(TrendingStoryFollow::class)->findBy(['user' => $userId]),
        );
        self::assertSame(
            [],
            $this->entityManager->getRepository(TrendingStoryHide::class)->findBy(['user' => $userId]),
        );
        self::assertSame(
            [],
            $this->entityManager->getRepository(RecommendationRun::class)->findBy(['user' => $userId]),
        );
        self::assertSame(
            [],
            $this->entityManager->getRepository(RecommendationSettings::class)->findBy(['user' => $userId]),
        );
        self::assertSame([], $this->entityManager->getRepository(RecommendationItem::class)->findBy(['run' => $runId]));
        self::assertSame(
            [],
            $this->entityManager->getRepository(RecommendationRunLog::class)->findBy(['run' => $runId]),
        );
        self::assertSame([], $this->entityManager->getRepository(ProfileRun::class)->findBy(['user' => $userId]));
        self::assertSame(
            [],
            $this->entityManager->getRepository(RecommendationRunLog::class)->findBy(['profileRun' => $profileRunId]),
        );
        $subscriptionTags = $this->entityManager->getRepository(SubscriptionTag::class)->findAll();
        self::assertSame([], $subscriptionTags);
        self::assertFalse(StoredUserSettings::reading($this->entityManager, $user)->isScrapeFallbackEnabled());
    }

    public function testAResetForgetsTheStorySettings(): void
    {
        [$user] = $this->seedAccount('reset-story-settings@example.com');
        $bystander = $this->user('reset-story-bystander@example.com');
        $this->entityManager->persist(new StorySettings($user));
        $this->entityManager->persist(new StorySettings($bystander));
        $this->entityManager->flush();
        $userId = $user->requireId();
        $bystanderId = $bystander->requireId();

        $this->reset()->reset($user);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(StorySettings::class, $userId));
        self::assertNotNull($this->entityManager->find(StorySettings::class, $bystanderId));
    }

    public function testAResetForgetsTheSavedSummariesAndLeavesTheirArticles(): void
    {
        [$user] = $this->seedAccount('reset-saved-summaries@example.com');
        $bystander = $this->user('reset-saved-summaries-bystander@example.com');
        $entry = $this->entityManager->getRepository(Entry::class)
            ->findOneBy(['guid.value' => 'g-reset-saved-summaries@example.com']);
        self::assertInstanceOf(Entry::class, $entry);
        $written = new \DateTimeImmutable('2026-12-12T10:00:00Z');
        foreach ([$user, $bystander] as $reader) {
            $this->entityManager->persist(
                ArticleSummary::forTarget(
                    $reader,
                    SummaryTarget::forEntry($entry, SummarySource::Reader),
                    'Text.',
                    null,
                    $written,
                ),
            );
        }
        $this->entityManager->flush();
        $userId = $user->requireId();
        $bystanderId = $bystander->requireId();

        $this->reset()->reset($user);

        $this->entityManager->clear();
        $summaries = $this->entityManager->getRepository(ArticleSummary::class);
        self::assertSame([], $summaries->findBy(['user' => $userId]));
        self::assertCount(1, $summaries->findBy(['user' => $bystanderId]));
    }

    public function testAResetForgetsTheOpenedPages(): void
    {
        [$user] = $this->seedAccount('reset-opened-pages@example.com');
        $bystander = $this->user('reset-opened-pages-bystander@example.com');
        $openedAt = new \DateTimeImmutable('2026-12-16T10:00:00Z');
        foreach ([$user, $bystander] as $reader) {
            OpenedPages::store($this->entityManager, $reader, 'https://example.com/opened', $openedAt);
        }
        $bystanderId = $bystander->requireId();

        $this->reset()->reset($user);

        self::assertEquals(
            [$bystanderId],
            $this->entityManager->getConnection()->fetchFirstColumn('SELECT user_id FROM opened_page'),
        );
    }

    public function testAResetForgetsTheSummarySettings(): void
    {
        [$user] = $this->seedAccount('reset-summary-settings@example.com');
        $bystander = $this->user('reset-summary-bystander@example.com');
        $this->entityManager->persist(new SummarySettings($user));
        $this->entityManager->persist(new SummarySettings($bystander));
        $this->entityManager->flush();
        $userId = $user->requireId();
        $bystanderId = $bystander->requireId();

        $this->reset()->reset($user);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(SummarySettings::class, $userId));
        self::assertNotNull($this->entityManager->find(SummarySettings::class, $bystanderId));
    }

    public function testAResetForgetsStoryAiRunsAndTheirCalls(): void
    {
        [$user] = $this->seedAccount('reset-story-runs@example.com');
        $storyRun = new StoryAiRun($user, StoryAiTask::Title, new \DateTimeImmutable('2026-08-05T00:00:00Z'));
        $this->entityManager->persist($storyRun);
        $this->entityManager->persist(
            RecommendationRunLog::forStoryAiRun($storyRun, '{}', new \DateTimeImmutable('2026-08-05T00:00:00Z')),
        );
        $this->entityManager->flush();
        $storyRunId = $storyRun->requireId();

        $this->reset()->reset($user);

        $connection = $this->entityManager->getConnection();
        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM story_ai_run WHERE id = ?', [$storyRunId]));
        self::assertEquals(
            0,
            $connection->fetchOne(
                'SELECT COUNT(*) FROM recommendation_run_log WHERE story_ai_run_id = ?',
                [$storyRunId],
            ),
        );
    }

    public function testAResetForgetsSummaryRunsAndTheirCalls(): void
    {
        [$user, , $entry] = $this->seedAccount('reset-summary-runs@example.com');
        $bystander = $this->user('reset-summary-runs-bystander@example.com');
        $target = SummaryTarget::forEntry($entry, SummarySource::Reader);
        $summaryRun = new SummaryRun($user, $target, new \DateTimeImmutable('2026-08-05T00:00:00Z'));
        $bystandersRun = new SummaryRun($bystander, $target, new \DateTimeImmutable('2026-08-05T00:00:00Z'));
        $this->entityManager->persist($summaryRun);
        $this->entityManager->persist($bystandersRun);
        $this->entityManager->persist(
            RecommendationRunLog::forSummaryRun($summaryRun, '{}', new \DateTimeImmutable('2026-08-05T00:00:00Z')),
        );
        $this->entityManager->persist(
            RecommendationRunLog::forSummaryRun($bystandersRun, '{}', new \DateTimeImmutable('2026-08-05T00:00:00Z')),
        );
        $this->entityManager->flush();
        $summaryRunId = $summaryRun->requireId();
        $bystandersRunId = $bystandersRun->requireId();

        $this->reset()->reset($user);

        $connection = $this->entityManager->getConnection();
        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM summary_run WHERE id = ?', [$summaryRunId]));
        self::assertEquals(
            0,
            $connection->fetchOne(
                'SELECT COUNT(*) FROM recommendation_run_log WHERE summary_run_id = ?',
                [$summaryRunId],
            ),
        );
        self::assertEquals(
            1,
            $connection->fetchOne('SELECT COUNT(*) FROM summary_run WHERE id = ?', [$bystandersRunId]),
        );
        self::assertEquals(
            1,
            $connection->fetchOne(
                'SELECT COUNT(*) FROM recommendation_run_log WHERE summary_run_id = ?',
                [$bystandersRunId],
            ),
        );
    }

    public function testAResetForgetsTheStreamSettingsAndMatches(): void
    {
        $user = $this->user('reset-stream@example.com');
        $bystander = $this->user('reset-stream-bystander@example.com');
        $this->seedStreamSettingsAndMatch($user);
        $this->seedStreamSettingsAndMatch($bystander);
        $userId = $user->requireId();
        $bystanderId = $bystander->requireId();

        $this->reset()->reset($user);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(YourStreamSettings::class, $userId));
        self::assertNotNull($this->entityManager->find(YourStreamSettings::class, $bystanderId));
        $streamEntries = $this->entityManager->getRepository(YourStreamEntry::class);
        self::assertSame([], $streamEntries->findBy(['user' => $userId]));
        self::assertCount(1, $streamEntries->findBy(['user' => $bystanderId]));
    }

    public function testAResetForgetsTheStreamWordsAndState(): void
    {
        $user = $this->user('reset-words@example.com');
        $bystander = $this->user('reset-words-bystander@example.com');
        foreach ([$user, $bystander] as $account) {
            $this->entityManager->persist(
                new YourStreamWord($account, FeedLanguage::English, 'solar', 'solar', 1.0, 1.0),
            );
            $this->entityManager->persist(new YourStreamState($account, 0));
        }
        $this->entityManager->flush();
        $userId = $user->requireId();
        $bystanderId = $bystander->requireId();

        $this->reset()->reset($user);

        $this->entityManager->clear();
        $words = $this->entityManager->getRepository(YourStreamWord::class);
        self::assertSame([], $words->findBy(['user' => $userId]));
        self::assertNull($this->entityManager->find(YourStreamState::class, $userId));
        self::assertCount(1, $words->findBy(['user' => $bystanderId]));
        self::assertNotNull($this->entityManager->find(YourStreamState::class, $bystanderId));
    }

    private function seedStreamSettingsAndMatch(User $user): void
    {
        $matchedAt = new \DateTimeImmutable('2026-08-05T00:00:00Z');
        $this->entityManager->persist(
            new YourStreamSettings($user, new YourStreamTuning(false, YourStreamPrecision::Narrow)),
        );
        $feed = new Feed('https://example.com/stream-' . $user->getEmail() . '.xml');
        $this->entityManager->persist($feed);
        $entry = new Entry($feed, 'stream', null, 'Solar', $matchedAt, $matchedAt);
        $this->entityManager->persist($entry);
        $this->entityManager->persist(new YourStreamEntry($user, $entry, $matchedAt, 2.0, 'solar'));
        $this->entityManager->flush();
    }

    public function testAWipedSubscriptionIsGoneWhenLookedUpByIdStraightAfterTheReset(): void
    {
        [$user] = $this->seedAccount('reset-identity-map@example.com');
        $subscription = $this->entityManager->getRepository(Subscription::class)->findOneBy(['user' => $user]);
        self::assertInstanceOf(Subscription::class, $subscription);
        $subscriptionId = $subscription->requireId();

        $this->reset()->reset($user);

        self::assertNull($this->entityManager->find(Subscription::class, $subscriptionId));
    }

    public function testLeavesTheAccountRowAndSharedRowsAlone(): void
    {
        [$user, $feed, $entry] = $this->seedAccount('reset-keeps@example.com');
        $userId = $user->requireId();
        $feedId = $feed->requireId();
        $entryId = $entry->requireId();

        $this->reset()->reset($user);

        $this->entityManager->clear();
        $kept = $this->entityManager->find(User::class, $userId);
        self::assertInstanceOf(User::class, $kept);
        self::assertSame('reset-keeps@example.com', $kept->getEmail());
        self::assertInstanceOf(Feed::class, $this->entityManager->find(Feed::class, $feedId));
        self::assertInstanceOf(Entry::class, $this->entityManager->find(Entry::class, $entryId));
    }

    public function testDoesNotTouchAnotherUsersRows(): void
    {
        [$victim] = $this->seedAccount('reset-target@example.com');
        [, , , $bystanderRun, $bystanderProfileRun] = $this->seedAccount('reset-bystander@example.com');
        $bystander = $bystanderRun->getUser();
        $bystanderId = $bystander->requireId();
        $bystanderRunId = $bystanderRun->requireId();
        $bystanderProfileRunId = $bystanderProfileRun->requireId();

        $this->reset()->reset($victim);

        $this->entityManager->clear();
        $bystanderSubscriptions = $this->entityManager
            ->getRepository(Subscription::class)
            ->findBy(['user' => $bystanderId]);
        self::assertCount(1, $bystanderSubscriptions);
        self::assertCount(1, $this->entityManager->getRepository(Tag::class)->findBy(['user' => $bystanderId]));
        self::assertCount(1, $this->entityManager->getRepository(SavedSearch::class)->findBy(['user' => $bystanderId]));
        self::assertCount(1, $this->entityManager->getRepository(EntryState::class)->findBy(['user' => $bystanderId]));
        // The one place an over-broad cascade from the victim's wipe would
        // surface: the bystander's own subscription/tag join row.
        self::assertCount(
            1,
            $this->entityManager
                ->getRepository(SubscriptionTag::class)
                ->findBy(['subscription' => $bystanderSubscriptions[0]]),
        );
        // The subquery must correlate by the right user; unlike the "gone" side, no run-delete cascade can mask this.
        self::assertCount(
            1,
            $this->entityManager->getRepository(RecommendationItem::class)->findBy(['run' => $bystanderRunId]),
        );
        self::assertCount(
            1,
            $this->entityManager->getRepository(RecommendationRunLog::class)->findBy(['run' => $bystanderRunId]),
        );
        self::assertCount(1, $this->entityManager->getRepository(ProfileRun::class)->findBy(['user' => $bystanderId]));
        self::assertCount(
            1,
            $this->entityManager
                ->getRepository(RecommendationRunLog::class)
                ->findBy(['profileRun' => $bystanderProfileRunId]),
        );
    }

    public function testAResetForgetsTheRulesAndTheEntriesTheyMutedButNotAnotherUsers(): void
    {
        [$user, , $entry] = $this->seedAccount('reset-muted@example.com');
        [$bystander, , $bystanderEntry] = $this->seedAccount('reset-muted-bystander@example.com');
        $this->muteEntry($user, $entry, $this->persistRule($user, RuleConditionKind::Words, 'mine'));
        $bystandersRule = $this->persistRule($bystander, RuleConditionKind::Words, 'mine');
        $this->muteEntry($bystander, $bystanderEntry, $bystandersRule);
        $userId = $user->requireId();
        $bystanderId = $bystander->requireId();

        $this->reset()->reset($user);

        $this->entityManager->clear();
        self::assertSame([], $this->entityManager->getRepository(Rule::class)->findBy(['user' => $userId]));
        self::assertSame([], $this->entityManager->getRepository(MutedEntry::class)->findBy(['user' => $userId]));
        self::assertCount(1, $this->entityManager->getRepository(Rule::class)->findBy(['user' => $bystanderId]));
        self::assertCount(1, $this->entityManager->getRepository(MutedEntry::class)->findBy(['user' => $bystanderId]));
    }

    public function testAResetForgetsTheLabelsTakenOffButNotAnotherUsers(): void
    {
        [$user, , $entry] = $this->seedAccount('reset-removals@example.com');
        [$bystander, , $bystanderEntry] = $this->seedAccount('reset-removals-bystander@example.com');
        $bystandersLabel = $this->labelNamed($bystander, 'Work');
        $this->entityManager->persist(new EntryLabelRemoval($this->labelNamed($user, 'Work'), $entry));
        $this->entityManager->persist(new EntryLabelRemoval($bystandersLabel, $bystanderEntry));
        $this->entityManager->flush();

        $this->reset()->reset($user);

        $this->entityManager->clear();
        $removals = $this->entityManager->getRepository(EntryLabelRemoval::class)->findAll();
        self::assertCount(1, $removals);
        self::assertSame($bystandersLabel->requireId(), $removals[0]->getLabel()->requireId());
    }

    public function testAResetRemovesTheUsersEpubFiles(): void
    {
        $user = $this->user('reset-epub@example.com');
        $theirs = $this->leaveEpubFile($user);
        $others = $this->leaveEpubFile($this->user('reset-epub-bystander@example.com'));

        $this->reset()->reset($user);

        self::assertDirectoryDoesNotExist($theirs);
        self::assertDirectoryExists($others);
    }

    public function testAFailedFileRemovalKeepsTheAccountsRows(): void
    {
        [$user] = $this->seedAccount('reset-stuck@example.com');
        $userId = $user->requireId();

        try {
            $this->buildResetWithUnremovableFiles()->reset($user);
            self::fail('The storage error must reach the caller.');
        } catch (IOException) {
        }

        $this->entityManager->clear();
        foreach ([Subscription::class, Tag::class, EntryState::class, RecommendationRun::class] as $owned) {
            self::assertSame(1, $this->entityManager->getRepository($owned)->count(['user' => $userId]), $owned);
        }
        $kept = $this->entityManager->find(User::class, $userId);
        self::assertInstanceOf(User::class, $kept);
        self::assertTrue(StoredUserSettings::reading($this->entityManager, $kept)->isScrapeFallbackEnabled());
    }

    private function buildResetWithUnremovableFiles(): AccountReset
    {
        $wipe = self::getContainer()->get(AccountWipeRepository::class);
        self::assertInstanceOf(AccountWipeRepository::class, $wipe);
        $readingSettings = self::getContainer()->get(ReadingSettingsRepository::class);
        self::assertInstanceOf(ReadingSettingsRepository::class, $readingSettings);

        return new AccountReset(
            $wipe,
            $readingSettings,
            $this->entityManager,
            $this->buildUnremovableEpubFiles(),
        );
    }

    public function testASecondResetIsANoOp(): void
    {
        [$user] = $this->seedAccount('reset-idempotent@example.com');
        $userId = $user->requireId();

        $this->reset()->reset($user);
        $freshUser = $this->entityManager->find(User::class, $userId);
        self::assertInstanceOf(User::class, $freshUser);
        $this->reset()->reset($freshUser);

        $this->entityManager->clear();
        self::assertInstanceOf(User::class, $this->entityManager->find(User::class, $userId));
        self::assertSame([], $this->entityManager->getRepository(Subscription::class)->findBy(['user' => $userId]));
        self::assertSame([], $this->entityManager->getRepository(Tag::class)->findBy(['user' => $userId]));
        self::assertSame([], $this->entityManager->getRepository(SavedSearch::class)->findBy(['user' => $userId]));
        self::assertSame([], $this->entityManager->getRepository(EntryState::class)->findBy(['user' => $userId]));
        self::assertSame(
            [],
            $this->entityManager->getRepository(RecommendationRun::class)->findBy(['user' => $userId]),
        );
        self::assertSame(
            [],
            $this->entityManager->getRepository(RecommendationSettings::class)->findBy(['user' => $userId]),
        );
    }
}
