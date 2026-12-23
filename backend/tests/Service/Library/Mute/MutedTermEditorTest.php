<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\MutedEntry;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermLimitReachedException;
use App\Service\Library\Mute\Exception\MutedTermNotAHandleException;
use App\Service\Library\Mute\Exception\MutedTermTakenException;
use App\Service\Library\Mute\Exception\MutedTermUnknownFeedException;
use App\Service\Library\Mute\Factory\MutedTermFactory;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Library\Mute\Model\MutedTermFeedsModel;
use App\Service\Library\Mute\MutedEntryMatcher;
use App\Service\Library\Mute\MutedTermEditor;
use App\Service\Library\Mute\MutedTermLock;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\MutedTermLockProbe;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SimulatedFailure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;

final class MutedTermEditorTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private MutedTermEditor $editor;
    private MutedEntryMatcher $matcher;
    private MutedEntryRepository $mutedEntries;
    private User $user;
    private Feed $feed;
    private Feed $otherFeed;
    private Subscription $subscription;
    private Subscription $otherSubscription;

    protected function setUp(): void
    {
        parent::setUp();

        $clock = new MockClock('2026-11-29 12:00:00');
        $this->matcher = ArrivedEntriesWiring::buildMatcher($this->entityManager, $clock);
        $mutedTerms = $this->entityManager->getRepository(MutedTerm::class);
        $mutedEntries = $this->entityManager->getRepository(MutedEntry::class);
        self::assertInstanceOf(MutedTermRepository::class, $mutedTerms);
        self::assertInstanceOf(MutedEntryRepository::class, $mutedEntries);
        $subscriptions = $this->entityManager->getRepository(Subscription::class);
        self::assertInstanceOf(SubscriptionRepository::class, $subscriptions);
        $this->mutedEntries = $mutedEntries;
        $this->editor = new MutedTermEditor(
            $mutedTerms,
            $mutedEntries,
            new MutedTermCandidateRepository($this->entityManager),
            $subscriptions,
            new MutedTermFactory(new NaiveUtcClock($clock)),
            $this->matcher,
            new MutedTermLock($this->locks()),
            $this->entityManager,
        );
        $this->user = $this->user('muter@example.com');
        $this->feed = $this->persistFeed('https://example.com/feed.xml');
        $this->otherFeed = $this->persistFeed('https://example.com/other.xml');
        $this->subscription = $this->subscribe($this->user, $this->feed);
        $this->otherSubscription = $this->subscribe($this->user, $this->otherFeed);
    }

    public function testAddStoresTheNormalizedTermAndAWaitingBackfill(): void
    {
        $this->persistEntry($this->feed, 'Older');
        $newest = $this->persistEntry($this->feed, 'Newest');

        $term = $this->addOnAllFeeds(MutedTermKind::Words, '  FC   Bayern ');

        self::assertNotNull($term->getId());
        self::assertSame('FC   Bayern', $term->getTerm());
        self::assertSame('fc bayern', $term->getNormalizedTerm());
        self::assertTrue($term->isBackfilling());
        self::assertSame($newest->requireId(), $term->getBackfillCeilingEntryId());
        self::assertSame(0, $term->getMatchedUpToEntryId());
    }

    public function testAddReadsTheCeilingOnceTheTermIsStored(): void
    {
        $this->persistEntry($this->feed, 'Newest');
        $recorder = $this->queryRecorder();

        $this->addOnAllFeeds(MutedTermKind::Words, 'Bayern');

        $statements = $recorder->queries();
        $stored = array_key_first(array_filter($statements, static fn (string $sql): bool => str_starts_with(
            $sql,
            'INSERT INTO muted_term',
        )));
        $ceiling = array_key_first(array_filter($statements, static fn (string $sql): bool => str_contains(
            $sql,
            'MAX(e0_.id)',
        )));
        self::assertNotNull($stored);
        self::assertNotNull($ceiling);
        self::assertGreaterThan($stored, $ceiling);
    }

    public function testAddRefusesADuplicateWhateverItsCase(): void
    {
        $this->addOnAllFeeds(MutedTermKind::Words, 'Bayern');

        $this->expectException(MutedTermTakenException::class);

        $this->addOnAllFeeds(MutedTermKind::Words, 'bayern');
    }

    public function testARacingDuplicateThatReachesTheUniqueKeyIsTaken(): void
    {
        $connection = $this->entityManager->getConnection();
        $userId = $this->user->requireId();
        $this->entityManager->getEventManager()->addEventListener(
            Events::prePersist,
            new class ($connection, $userId) {
                public function __construct(
                    private readonly Connection $connection,
                    private readonly int $userId,
                ) {
                }

                public function prePersist(PrePersistEventArgs $event): void
                {
                    if (!$event->getObject() instanceof MutedTerm) {
                        return;
                    }
                    $this->connection->executeStatement(
                        'INSERT INTO muted_term (user_id, kind, term, normalized_term, created_at,'
                        . ' matched_up_to_entry_id, backfill_ceiling_entry_id)'
                        . " VALUES (:user, 'words', 'Racer', 'racer', '2026-11-29 12:00:00', 0, 0)",
                        ['user' => $this->userId],
                    );
                }
            },
        );

        $this->expectException(MutedTermTakenException::class);

        $this->addOnAllFeeds(MutedTermKind::Words, 'Racer');
    }

    public function testTheSameTextIsNoDuplicateUnderTheOtherKind(): void
    {
        $this->addOnAllFeeds(MutedTermKind::Words, 'troll');

        $term = $this->addOnAllFeeds(MutedTermKind::Account, 'troll');

        self::assertSame(MutedTermKind::Account, $term->getKind());
    }

    public function testAddRefusesTheHundredAndFirstTerm(): void
    {
        for ($index = 1; $index < MutedTermEditor::TERMS_PER_USER; $index++) {
            $this->persistMutedTerm($this->user, MutedTermKind::Words, 'term ' . $index);
        }
        $this->addOnAllFeeds(MutedTermKind::Words, 'the hundredth');

        $this->expectException(MutedTermLimitReachedException::class);

        $this->addOnAllFeeds(MutedTermKind::Words, 'one too many');
    }

    public function testAddRefusesAnAccountTermThatIsNoHandle(): void
    {
        $this->expectException(MutedTermNotAHandleException::class);

        $this->addOnAllFeeds(MutedTermKind::Account, 'did:plc:x');
    }

    public function testAddRefusesABlankTerm(): void
    {
        $this->expectException(InvalidMutedTermException::class);

        $this->addOnAllFeeds(MutedTermKind::Words, '   ');
    }

    public function testAddAcceptsATermAtTheLengthLimit(): void
    {
        $text = str_repeat('ü', MutedTerm::TERM_MAX_LENGTH);

        $term = $this->addOnAllFeeds(MutedTermKind::Words, $text);

        self::assertSame($text, $term->getTerm());
    }

    public function testAddRefusesATermOverTheLengthLimit(): void
    {
        $this->expectException(InvalidMutedTermException::class);

        $this->addOnAllFeeds(MutedTermKind::Words, str_repeat('ü', MutedTerm::TERM_MAX_LENGTH + 1));
    }

    public function testRemovingOneOfTwoMatchingTermsKeepsTheEntryMutedByTheOther(): void
    {
        $first = $this->persistMutedTerm($this->user, MutedTermKind::Words, '(g+)');
        $this->persistMutedTerm($this->user, MutedTermKind::Words, 'tablet');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);

        $this->editor->remove($first);

        $reasons = $this->mutedEntries->findReasonsForUser($this->user->requireId(), [$entry->requireId()]);
        self::assertSame(
            ['tablet'],
            array_map(static fn (MutedTermDefinitionModel $reason): string => $reason->term, array_values($reasons)),
        );
    }

    public function testRemovingTheLastTermReadsNoEntryToMatchAgain(): void
    {
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, '(g+)');
        $this->matcher->matchArrived([$this->persistEntry($this->feed, '(g+) tablet')]);
        $recorder = $this->queryRecorder();

        $this->editor->remove($term);

        self::assertSame([], $recorder->queriesMatching('FROM entry '));
    }

    public function testRemovingTheOnlyTermUnmutes(): void
    {
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, '(g+)');
        $termId = $term->requireId();
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);

        $this->editor->remove($term);

        self::assertSame([], $this->mutedEntries->findReasonsForUser($this->user->requireId(), [$entry->requireId()]));
        self::assertNull($this->entityManager->getRepository(MutedTerm::class)->find($termId));
    }

    public function testAddStoresTheChosenFeeds(): void
    {
        $this->persistEntry($this->feed, '(g+) here');

        $term = $this->reload($this->editor->add(
            $this->user,
            new MutedTermDefinitionModel(MutedTermKind::Words, '(g+)'),
            $this->only($this->subscription),
        ));

        self::assertChosenFeeds($term, $this->feed);
        self::assertTrue($term->isBackfilling());
    }

    /** @param \Closure(int, int): list<int> $chooseIds from an id of the user's own and another user's */
    #[DataProvider('feedsThatAreNotAllTheUsersOwn')]
    public function testAddRefusesFeedsThatAreNotAllTheUsersOwn(\Closure $chooseIds): void
    {
        $foreign = $this->subscribe($this->user('other@example.com'), $this->otherFeed);
        $chosenIds = $chooseIds($this->subscription->requireId(), $foreign->requireId());

        try {
            $this->editor->add(
                $this->user,
                new MutedTermDefinitionModel(MutedTermKind::Words, '(g+)'),
                new MutedTermFeedsModel(false, $chosenIds),
            );
            self::fail('The choice was accepted.');
        } catch (MutedTermUnknownFeedException) {
            $this->entityManager->flush();
        }

        self::assertSame([], $this->entityManager->getRepository(MutedTerm::class)->findAll());
    }

    /** @param \Closure(int, int): list<int> $chooseIds from an id of the user's own and another user's */
    #[DataProvider('feedsThatAreNotAllTheUsersOwn')]
    public function testAChangeRefusesFeedsThatAreNotAllTheUsersOwn(\Closure $chooseIds): void
    {
        $foreign = $this->subscribe($this->user('other@example.com'), $this->otherFeed);
        $term = $this->persistFinishedTermOn($this->feed);

        $this->expectException(MutedTermUnknownFeedException::class);

        $this->editor->changeFeeds(
            $term,
            new MutedTermFeedsModel(false, $chooseIds($this->subscription->requireId(), $foreign->requireId())),
        );
    }

    /** @return iterable<string, array{\Closure(int, int): list<int>}> */
    public static function feedsThatAreNotAllTheUsersOwn(): iterable
    {
        yield 'foreign' => [static fn (int $ownId, int $foreignId): array => [$ownId, $foreignId]];
        yield 'unknown' => [static fn (int $ownId, int $foreignId): array => [$ownId, $foreignId + 1000]];
        yield 'repeated' => [static fn (int $ownId, int $foreignId): array => [$ownId, $ownId]];
    }

    public function testDroppingAFeedBringsItsPostsBackAtOnce(): void
    {
        [$kept, $dropped] = $this->persistMatchingPosts();
        $term = $this->persistRestrictedTerm(
            $this->user,
            MutedTermKind::Words,
            '(g+)',
            $this->feed,
            $this->otherFeed,
        );
        $this->matcher->matchArrived([$kept, $dropped]);

        $this->editor->changeFeeds($term, $this->only($this->subscription));

        self::assertSame([$kept->requireId() => '(g+)'], $this->findReasons($kept, $dropped));
        $stored = $this->reload($term);
        self::assertChosenFeeds($stored, $this->feed);
        self::assertFalse($stored->isBackfilling());
    }

    public function testDroppingAFeedBringsBackMorePostsThanOneDeleteTakes(): void
    {
        $term = $this->persistRestrictedTerm($this->user, MutedTermKind::Words, '(g+)', $this->feed, $this->otherFeed);
        $published = new \DateTimeImmutable('2026-11-29 10:00:00');
        for ($index = 0; $index < 501; ++$index) {
            $entry = new Entry($this->otherFeed, 'bulk-' . $index, null, '(g+)', $published, $published);
            $this->entityManager->persist($entry);
            $this->entityManager->persist(new MutedEntry($this->user, $entry, $term, $published));
        }
        $this->entityManager->flush();

        $this->editor->changeFeeds($term, $this->only($this->subscription));

        self::assertSame(0, $this->entityManager->getRepository(MutedEntry::class)->count([]));
    }

    public function testEveryPostAnotherTermMutesStaysHiddenUnderThatTerm(): void
    {
        [$kept, $dropped] = $this->persistMatchingPosts();
        $alsoDropped = $this->persistEntry($this->otherFeed, '(g+) elsewhere again');
        $term = $this->persistRestrictedTerm(
            $this->user,
            MutedTermKind::Words,
            '(g+)',
            $this->feed,
            $this->otherFeed,
        );
        $this->persistMutedTerm($this->user, MutedTermKind::Words, 'elsewhere');
        $this->matcher->matchArrived([$kept, $dropped, $alsoDropped]);
        self::assertSame('(g+)', $this->findReasons($dropped)[$dropped->requireId()]);

        $this->editor->changeFeeds($term, $this->only($this->subscription));

        self::assertSame(
            [
                $kept->requireId() => '(g+)',
                $dropped->requireId() => 'elsewhere',
                $alsoDropped->requireId() => 'elsewhere',
            ],
            $this->findReasons($kept, $dropped, $alsoDropped),
        );
    }

    public function testFromAllFeedsToSomeDropsTheRest(): void
    {
        [$kept, $dropped] = $this->persistMatchingPosts();
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, '(g+)');
        $this->matcher->matchArrived([$kept, $dropped]);

        $this->editor->changeFeeds($term, $this->only($this->subscription));

        self::assertSame([$kept->requireId() => '(g+)'], $this->findReasons($kept, $dropped));
        $stored = $this->reload($term);
        self::assertChosenFeeds($stored, $this->feed);
        self::assertFalse($stored->isBackfilling());
    }

    public function testAddingAFeedMatchesItsOlderPostsInTheBackground(): void
    {
        [$kept, $added] = $this->persistMatchingPosts();
        $term = $this->persistFinishedTermOn($this->feed);
        $this->matcher->matchArrived([$kept, $added]);

        $this->editor->changeFeeds($term, $this->only($this->subscription, $this->otherSubscription));

        self::assertSame([$kept->requireId() => '(g+)'], $this->findReasons($kept, $added));
        $stored = $this->reload($term);
        self::assertChosenFeeds($stored, $this->feed, $this->otherFeed);
        self::assertBackfillStartsOver($stored, $added);
    }

    public function testFromSomeFeedsToAllMatchesInTheBackground(): void
    {
        [$kept, $added] = $this->persistMatchingPosts();
        $term = $this->persistFinishedTermOn($this->feed);
        $this->matcher->matchArrived([$kept, $added]);

        $this->editor->changeFeeds($term, new MutedTermFeedsModel(true, []));

        self::assertSame([$kept->requireId() => '(g+)'], $this->findReasons($kept, $added));
        $stored = $this->reload($term);
        self::assertTrue($stored->isForAllFeeds());
        self::assertSame([], $stored->getSubscriptions());
        self::assertBackfillStartsOver($stored, $added);
    }

    public function testSwappingFeedsDropsOneAndMatchesTheOther(): void
    {
        [$dropped, $added] = $this->persistMatchingPosts();
        $term = $this->persistFinishedTermOn($this->feed);
        $this->matcher->matchArrived([$dropped, $added]);

        $this->editor->changeFeeds($term, $this->only($this->otherSubscription));

        self::assertSame([], $this->findReasons($dropped, $added));
        $stored = $this->reload($term);
        self::assertChosenFeeds($stored, $this->otherFeed);
        self::assertBackfillStartsOver($stored, $added);
    }

    public function testATermWithNoFeedLeftCanBeGivenAFeed(): void
    {
        $this->persistEntry($this->feed, '(g+) here');
        $term = $this->persistRestrictedTerm($this->user, MutedTermKind::Words, '(g+)');

        $this->editor->changeFeeds($term, $this->only($this->subscription));

        $stored = $this->reload($term);
        self::assertChosenFeeds($stored, $this->feed);
        self::assertTrue($stored->isBackfilling());
    }

    public function testAnUnchangedChoiceDoesNothing(): void
    {
        $this->persistMatchingPosts();
        $term = $this->persistRestrictedTerm(
            $this->user,
            MutedTermKind::Words,
            '(g+)',
            $this->feed,
            $this->otherFeed,
        );
        $recorder = $this->queryRecorder();

        $this->editor->changeFeeds($term, $this->only($this->otherSubscription, $this->subscription));

        self::assertSame([], $recorder->queriesMatching('DELETE FROM muted_entry'));
        self::assertFalse($this->reload($term)->isBackfilling());
    }

    public function testAnAddedFeedRestartsABackfillThatAdvancedMeanwhile(): void
    {
        $this->persistMatchingPosts();
        $term = $this->persistRestrictedTerm($this->user, MutedTermKind::Words, '(g+)', $this->feed);
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE muted_term SET matched_up_to_entry_id = 1, backfill_ceiling_entry_id = 1 WHERE id = :term',
            ['term' => $term->requireId()],
        );

        $this->editor->changeFeeds($term, $this->only($this->subscription, $this->otherSubscription));

        self::assertSame(0, $this->reload($term)->getMatchedUpToEntryId());
    }

    public function testAChangeIsJudgedAgainstTheStoredFeeds(): void
    {
        [, $newest] = $this->persistMatchingPosts();
        $term = $this->persistFinishedTermOn($this->feed);
        self::assertChosenFeeds($term, $this->feed);
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE muted_term_subscription SET subscription_id = :other WHERE muted_term_id = :term',
            ['other' => $this->otherSubscription->requireId(), 'term' => $term->requireId()],
        );

        $this->editor->changeFeeds($term, $this->only($this->subscription));

        $stored = $this->reload($term);
        self::assertChosenFeeds($stored, $this->feed);
        self::assertBackfillStartsOver($stored, $newest);
    }

    public function testAChangeHoldsTheTermsLockUntilTheRestartIsStored(): void
    {
        $this->persistMatchingPosts();
        $term = $this->persistFinishedTermOn($this->feed);
        $probe = new MutedTermLockProbe($this->locks(), $term->requireId());
        $this->entityManager->getEventManager()->addEventListener([Events::postLoad, Events::onFlush], $probe);

        $this->editor->changeFeeds($term, $this->only($this->otherSubscription));

        self::assertSame([false], array_unique($probe->freeAtReads()));
        self::assertSame([false], array_unique($probe->freeAtFlushes()));
        self::assertTrue($probe->isFree());
    }

    public function testAFailedReMatchLeavesTheRestartStored(): void
    {
        [$dropped, $added] = $this->persistMatchingPosts();
        $term = $this->persistFinishedTermOn($this->feed);
        $this->persistMutedTerm($this->user, MutedTermKind::Words, 'here');
        $this->matcher->matchArrived([$dropped, $added]);
        $this->queryRecorder()->failQueriesMatching('INTO muted_entry');

        try {
            $this->editor->changeFeeds($term, $this->only($this->otherSubscription));
            self::fail('The re-match did not fail.');
        } catch (SimulatedFailure) {
        }

        $stored = $this->reload($term);
        self::assertChosenFeeds($stored, $this->otherFeed);
        self::assertBackfillStartsOver($stored, $added);
    }

    public function testAReplacementJoinsTheFeedsATermAlreadyHas(): void
    {
        $term = $this->persistRestrictedTerm($this->user, MutedTermKind::Words, '(g+)', $this->feed, $this->otherFeed);
        $replacementFeed = $this->persistFeed('https://example.com/replacement.xml');
        $replacement = $this->subscribe($this->user, $replacementFeed);

        $this->editor->replaceSubscription($this->subscription, $replacement);

        self::assertChosenFeeds($this->reload($term), $this->feed, $this->otherFeed, $replacementFeed);
    }

    public function testReplacingASubscriptionLeavesTermsThatDidNotChooseItUntouched(): void
    {
        $this->persistMatchingPosts();
        $replacement = $this->subscribe($this->user, $this->persistFeed('https://example.com/replacement.xml'));
        $onOtherFeed = $this->persistFinishedTermOn($this->otherFeed);
        $onAllFeeds = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'elsewhere');

        $this->editor->replaceSubscription($this->subscription, $replacement);

        self::assertChosenFeeds($this->reload($onOtherFeed), $this->otherFeed);
        $stored = $this->reload($onAllFeeds);
        self::assertTrue($stored->isForAllFeeds());
        self::assertSame([], $stored->getSubscriptions());
    }

    private static function assertChosenFeeds(MutedTerm $term, Feed ...$feeds): void
    {
        self::assertFalse($term->isForAllFeeds());
        self::assertSame(
            array_map(static fn (Feed $feed): int => $feed->requireId(), array_values($feeds)),
            array_map(
                static fn (Subscription $subscription): int => $subscription->getFeed()->requireId(),
                $term->getSubscriptions(),
            ),
        );
    }

    private static function assertBackfillStartsOver(MutedTerm $term, Entry $newest): void
    {
        self::assertSame(0, $term->getMatchedUpToEntryId());
        self::assertSame($newest->requireId(), $term->getBackfillCeilingEntryId());
    }

    private function addOnAllFeeds(MutedTermKind $kind, string $text): MutedTerm
    {
        return $this->editor->add(
            $this->user,
            new MutedTermDefinitionModel($kind, $text),
            new MutedTermFeedsModel(true, []),
        );
    }

    private function only(Subscription ...$subscriptions): MutedTermFeedsModel
    {
        return new MutedTermFeedsModel(false, array_map(
            static fn (Subscription $subscription): int => $subscription->requireId(),
            array_values($subscriptions),
        ));
    }

    /** @return array{Entry, Entry} one post in the feed, then one in the other feed */
    private function persistMatchingPosts(): array
    {
        return [
            $this->persistEntry($this->feed, '(g+) here'),
            $this->persistEntry($this->otherFeed, '(g+) elsewhere'),
        ];
    }

    private function persistFinishedTermOn(Feed $feed): MutedTerm
    {
        $term = $this->persistRestrictedTerm($this->user, MutedTermKind::Words, '(g+)', $feed);
        $term->startBackfillUpTo(1);
        $term->advanceMatchedUpTo(1);
        $this->entityManager->flush();

        return $term;
    }

    private function reload(MutedTerm $term): MutedTerm
    {
        $this->entityManager->clear();
        $stored = $this->entityManager->find(MutedTerm::class, $term->requireId());
        self::assertInstanceOf(MutedTerm::class, $stored);

        return $stored;
    }

    /** @return array<int, string> the muting term by entry id; no key for a post that is not muted */
    private function findReasons(Entry ...$entries): array
    {
        $reasons = $this->mutedEntries->findReasonsForUser(
            $this->user->requireId(),
            array_map(static fn (Entry $entry): int => $entry->requireId(), array_values($entries)),
        );
        ksort($reasons);

        return array_map(static fn (MutedTermDefinitionModel $reason): string => $reason->term, $reasons);
    }

    private function locks(): LockFactory
    {
        $locks = self::getContainer()->get(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $locks);

        return $locks;
    }

    private function queryRecorder(): QueryRecorder
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        return $recorder;
    }
}
