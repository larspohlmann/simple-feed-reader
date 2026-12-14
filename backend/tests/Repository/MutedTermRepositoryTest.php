<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\MutedTerm;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Repository\Exception\RecordNotFoundException;
use App\Repository\MutedTermRepository;
use App\Service\Library\Mute\Model\MutedTermModel;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class MutedTermRepositoryTest extends DbTestCase
{
    use MutesEntries;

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
        $userIds = [$this->user->requireId(), $this->other->requireId()];

        self::assertEquals(
            [
                new MutedTermModel($bayern->requireId(), $this->user->requireId(), MutedTermKind::Words, 'bayern'),
                new MutedTermModel($hamburg->requireId(), $this->other->requireId(), MutedTermKind::Account, 'hamburg'),
            ],
            $this->terms()->findModelsForUsers($userIds),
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

    private function terms(): MutedTermRepository
    {
        $repository = $this->entityManager->getRepository(MutedTerm::class);
        self::assertInstanceOf(MutedTermRepository::class, $repository);

        return $repository;
    }
}
