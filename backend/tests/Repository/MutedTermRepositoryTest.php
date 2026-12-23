<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Feed;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Repository\Exception\RecordNotFoundException;
use App\Repository\MutedTermRepository;
use App\Service\Library\Mute\Model\MutedTermModel;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\RecordsQueries;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class MutedTermRepositoryTest extends DbTestCase
{
    use MutesEntries;
    use RecordsQueries;

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('mute-owner@example.com', new \DateTimeImmutable('2026-11-29 10:00:00'));
        $this->other = new User('mute-other@example.com', new \DateTimeImmutable('2026-11-29 10:00:00'));
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->other);
        $this->entityManager->flush();
    }

    public function testFindForUserListsOnlyThatUsersTermsOldestFirst(): void
    {
        $first = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'Bayern');
        $this->persistMutedTerm($this->other, MutedTermKind::Words, 'Hamburg');
        $second = $this->persistMutedTerm($this->user, MutedTermKind::Account, '@alice');

        self::assertSame(
            [$first->requireId(), $second->requireId()],
            array_map(
                static fn (MutedTerm $term): int => $term->requireId(),
                $this->terms()->findForUser($this->user->requireId()),
            ),
        );
    }

    public function testFindModelsForUsersSpansTheListedUsersAndCountForUserCountsOne(): void
    {
        $bayern = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'Bayern');
        $hamburg = $this->persistMutedTerm($this->other, MutedTermKind::Account, '@Hamburg');
        [$userId, $otherId] = [$this->user->requireId(), $this->other->requireId()];

        self::assertEquals(
            [
                new MutedTermModel($bayern->requireId(), $userId, MutedTermKind::Words, 'bayern', null),
                new MutedTermModel($hamburg->requireId(), $otherId, MutedTermKind::Account, 'hamburg', null),
            ],
            $this->terms()->findModelsForUsers([$userId, $otherId]),
        );
        self::assertSame([], $this->terms()->findModelsForUsers([]));
        self::assertSame(1, $this->terms()->countForUser($this->user->requireId()));
    }

    public function testExistsForUserComparesTheNormalizedTermExactly(): void
    {
        $this->persistMutedTerm($this->user, MutedTermKind::Words, 'Bayern');
        $userId = $this->user->requireId();

        self::assertTrue($this->terms()->existsForUser($userId, MutedTermKind::Words, 'bayern'));
        self::assertFalse($this->terms()->existsForUser($userId, MutedTermKind::Words, 'bayérn'));
        self::assertFalse($this->terms()->existsForUser($userId, MutedTermKind::Account, 'bayern'));
        self::assertFalse($this->terms()->existsForUser($this->other->requireId(), MutedTermKind::Words, 'bayern'));
    }

    public function testRequireOneForUserRefusesAnotherUsersTerm(): void
    {
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'Bayern');

        self::assertSame(
            $term->requireId(),
            $this->terms()->requireOneForUser($this->user->requireId(), $term->requireId())->requireId(),
        );
        $this->expectException(RecordNotFoundException::class);

        $this->terms()->requireOneForUser($this->other->requireId(), $term->requireId());
    }

    public function testFindBackfillingTermIdsListsOnlyTermsBelowTheirCeiling(): void
    {
        $caughtUp = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'done');
        $caughtUp->startBackfillUpTo(10);
        $caughtUp->advanceMatchedUpTo(10);
        $running = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'running');
        $running->startBackfillUpTo(10);
        $running->advanceMatchedUpTo(4);
        $this->persistMutedTerm($this->user, MutedTermKind::Words, 'fresh');
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame([$running->requireId()], $this->terms()->findBackfillingTermIds());
        self::assertTrue($this->terms()->hasBackfilling());
    }

    public function testHasBackfillingIsFalseOnceEveryTermCaughtUp(): void
    {
        $caughtUp = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'done');
        $caughtUp->startBackfillUpTo(10);
        $caughtUp->advanceMatchedUpTo(10);
        $this->persistMutedTerm($this->user, MutedTermKind::Words, 'fresh');
        $this->entityManager->flush();

        self::assertSame([], $this->terms()->findBackfillingTermIds());
        self::assertFalse($this->terms()->hasBackfilling());
    }

    public function testHasMutedTermIgnoresWhetherTheBackfillIsDone(): void
    {
        self::assertFalse($this->terms()->hasMutedTerm());

        $caughtUp = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'done');
        $caughtUp->startBackfillUpTo(10);
        $caughtUp->advanceMatchedUpTo(10);
        $this->entityManager->flush();

        self::assertTrue($this->terms()->hasMutedTerm());
    }

    public function testTheSameNormalizedTermTwiceForOneUserAndKindIsRefusedByTheDatabase(): void
    {
        $this->persistMutedTerm($this->user, MutedTermKind::Words, 'Bayern');
        $this->persistMutedTerm($this->other, MutedTermKind::Words, 'Bayern');
        $this->persistMutedTerm($this->user, MutedTermKind::Account, 'bayern');
        $this->expectException(UniqueConstraintViolationException::class);

        $this->persistMutedTerm($this->user, MutedTermKind::Words, 'BAYERN');
    }

    public function testUnsubscribingTakesTheFeedOutOfTheTerm(): void
    {
        $left = $this->persistSubscription('https://a.example.com/feed');
        $stays = $this->persistSubscription('https://b.example.com/feed');
        $this->persistRestrictedTerm(
            $this->user,
            MutedTermKind::Words,
            'Bayern',
            $left->getFeed(),
            $stays->getFeed(),
        );

        $this->deleteSubscription($left);

        [$term] = $this->terms()->findForUser($this->user->requireId());
        self::assertSame([$stays->requireId()], $this->subscriptionIds($term));
    }

    public function testUnsubscribingTheLastFeedLeavesTheTermRestricted(): void
    {
        $only = $this->persistSubscription('https://a.example.com/feed');
        $this->persistRestrictedTerm($this->user, MutedTermKind::Words, 'Bayern', $only->getFeed());

        $this->deleteSubscription($only);

        [$term] = $this->terms()->findForUser($this->user->requireId());
        self::assertFalse($term->isForAllFeeds());
        self::assertSame([], $term->getSubscriptions());
    }

    public function testFindForUserReadsTheChosenFeedsInOneQuery(): void
    {
        $first = $this->persistSubscription('https://a.example.com/feed');
        $second = $this->persistSubscription('https://b.example.com/feed');
        $this->persistRestrictedTerm($this->user, MutedTermKind::Words, 'Bayern', $first->getFeed());
        $this->persistRestrictedTerm($this->user, MutedTermKind::Words, 'Hamburg', $second->getFeed());
        $this->entityManager->clear();
        $this->startRecordingQueries();

        $chosen = array_map($this->subscriptionIds(...), $this->terms()->findForUser($this->user->requireId()));

        self::assertSame([[$first->requireId()], [$second->requireId()]], $chosen);
        self::assertCount(1, $this->recordedQueriesMatching('#muted_term_subscription#'));
    }

    public function testFindChosenFeedIdsIsKeyedByTerm(): void
    {
        $feedA = $this->persistSubscription('https://a.example.com/feed')->getFeed();
        $feedB = $this->persistSubscription('https://b.example.com/feed')->getFeed();
        $first = $this->persistRestrictedTerm($this->user, MutedTermKind::Words, 'Bayern', $feedA, $feedB);
        $second = $this->persistRestrictedTerm($this->user, MutedTermKind::Words, 'Hamburg', $feedB);
        $emptied = $this->persistRestrictedTerm($this->user, MutedTermKind::Words, 'Bremen');
        $this->persistRestrictedTerm($this->user, MutedTermKind::Words, 'unasked', $feedA);

        self::assertSame(
            [
                $first->requireId() => [$feedA->requireId(), $feedB->requireId()],
                $second->requireId() => [$feedB->requireId()],
            ],
            $this->terms()->findChosenFeedIds([$first->requireId(), $second->requireId(), $emptied->requireId()]),
        );
        self::assertSame([], $this->terms()->findChosenFeedIds([]));
    }

    private function persistSubscription(string $url): Subscription
    {
        $createdAt = new \DateTimeImmutable('2026-11-29 11:00:00');
        $subscription = new Subscription($this->user, $this->persistFeed($url), $createdAt);
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        return $subscription;
    }

    /** Raw SQL, so only the database's cascade can take the link with it. */
    private function deleteSubscription(Subscription $subscription): void
    {
        $this->entityManager->getConnection()->delete('subscription', ['id' => $subscription->requireId()]);
        $this->entityManager->clear();
    }

    /** @return list<int> */
    private function subscriptionIds(MutedTerm $term): array
    {
        return array_map(
            static fn (Subscription $subscription): int => $subscription->requireId(),
            $term->getSubscriptions(),
        );
    }

    private function terms(): MutedTermRepository
    {
        $repository = $this->entityManager->getRepository(MutedTerm::class);
        self::assertInstanceOf(MutedTermRepository::class, $repository);

        return $repository;
    }
}
