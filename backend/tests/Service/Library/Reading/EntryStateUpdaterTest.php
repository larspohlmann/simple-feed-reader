<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Reading;

use App\Entity\Entry;
use App\Entity\EntryMarks;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Enum\UserChangeKind;
use App\Repository\EntryListRepository;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Library\Reading\EntryStateUpdater;
use App\Service\Library\Reading\Model\EntryStateChangeModel;
use App\Service\Library\Reading\Model\UpdatedEntryStateModel;
use App\Service\Library\SavedPosts\SavedFeeds;
use App\Tests\DbTestCase;
use App\Tests\Support\LemmyPostCopies;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SavedPostFixtures;
use App\Tests\Support\StoredUserSettings;

final class EntryStateUpdaterTest extends DbTestCase
{
    use MutesEntries;
    use ReadsListCacheServices;

    /** @return array{User, Entry, Entry} */
    private function seedGroup(): array
    {
        $user = new User('mirror@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($user);

        $feedA = new Feed('https://example.com/mirror-a.xml');
        $this->entityManager->persist($feedA);
        $this->entityManager->persist(new Subscription($user, $feedA, new \DateTimeImmutable('2026-07-01T00:00:00Z')));

        $feedB = new Feed('https://example.com/mirror-b.xml');
        $this->entityManager->persist($feedB);
        $this->entityManager->persist(new Subscription($user, $feedB, new \DateTimeImmutable('2026-07-01T00:00:00Z')));

        $effectiveDate = new \DateTimeImmutable('2026-07-05T00:00:00Z');
        $target = new Entry(
            $feedA,
            'mirror-target',
            'https://news.example.com/shared',
            'Shared Article A',
            $effectiveDate,
            $effectiveDate,
            'shared-url-hash',
        );
        $this->entityManager->persist($target);
        $sibling = new Entry(
            $feedB,
            'mirror-sibling',
            'https://news.example.com/shared',
            'Shared Article B',
            $effectiveDate,
            $effectiveDate,
            'shared-url-hash',
        );
        $this->entityManager->persist($sibling);
        $this->entityManager->flush();

        return [$user, $target, $sibling];
    }

    private function change(
        ?bool $isHidden = null,
        ?bool $isFavorite = null,
        ?bool $isKept = null,
        ?bool $isViewed = null,
        ?bool $isShared = null,
    ): EntryStateChangeModel {
        return new EntryStateChangeModel($isHidden, $isFavorite, $isKept, $isViewed, $isShared);
    }

    /** The persisted state, or an unpersisted all-false default when no row was ever created for it. */
    private function readStateOrDefault(User $user, Entry $entry): EntryState
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(EntryState::class)
            ->findOneForUserEntry($user->requireId(), $entry->requireId())
            ?? new EntryState($user, $entry);
    }

    private function findSharedAt(User $user, Entry $entry): ?\DateTimeImmutable
    {
        return $this->entityManager->getRepository(EntryShare::class)
            ->findSharedAt($user->requireId(), $entry->requireId());
    }

    /**
     * Null when no row was ever created. readStateOrDefault() cannot tell that apart from a row created but never
     * written to: its unpersisted fallback reads all-false too.
     */
    private function findPersistedState(User $user, Entry $entry): ?EntryState
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(EntryState::class)
            ->findOneForUserEntry($user->requireId(), $entry->requireId());
    }

    private function rows(): EntryListRepository
    {
        $repository = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $repository);

        return $repository;
    }

    private function updater(): EntryStateUpdater
    {
        $service = self::getContainer()->get(EntryStateUpdater::class);
        self::assertInstanceOf(EntryStateUpdater::class, $service);

        return $service;
    }

    public function testReadMirrorsToTheSubscribedSibling(): void
    {
        [$user, $target, $sibling] = $this->seedGroup();
        $row = $this->rows()->getRowForUser($user->requireId(), $target->requireId());

        $this->updater()->apply($user, $row, $this->change(isHidden: true));

        self::assertTrue($this->readStateOrDefault($user, $target)->isHidden());
        self::assertTrue($this->readStateOrDefault($user, $sibling)->isHidden());
    }

    public function testAReadStateChangeRecordsTheEntryAndItsCopies(): void
    {
        [$user, $target, $sibling] = $this->seedGroup();

        $this->applyChange($user, $target, $this->change(isHidden: true));

        self::assertEquals(
            [
                $target->requireId() => new RecordedEntryStateModel($target->requireId(), true, false),
                $sibling->requireId() => new RecordedEntryStateModel($sibling->requireId(), true, false),
            ],
            $this->userChanges()->findSince($user->requireId(), 0)->collectEntryStates(),
        );
        self::assertSame(
            [UserChangeKind::EntryState, UserChangeKind::EntryState],
            $this->collectRecordedKinds($user->requireId()),
        );
    }

    public function testFavouritingAnUnmutedEntryRecordsNothing(): void
    {
        [$user, $target] = $this->seedGroup();

        $this->applyChange($user, $target, $this->change(isFavorite: true));

        self::assertSame([], $this->collectRecordedKinds($user->requireId()));
    }

    public function testKeepingAMutedEntryRecordsReaderWide(): void
    {
        [$user, $target] = $this->seedGroup();
        $this->muteEntry($user, $target, $this->persistRule($user, RuleConditionKind::Words, 'shared'));

        $this->applyChange($user, $target, $this->change(isKept: true));

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testFavoritingStampsTheClocksNowAndUnfavoritingClearsIt(): void
    {
        [$user, $target] = $this->seedGroup();
        $before = time();

        $this->applyChange($user, $target, $this->change(isFavorite: true));

        $favoritedAt = $this->readStateOrDefault($user, $target)->getFavoritedAt();
        self::assertNotNull($favoritedAt);
        self::assertGreaterThanOrEqual($before, $favoritedAt->getTimestamp());
        self::assertLessThanOrEqual(time(), $favoritedAt->getTimestamp());

        $this->applyChange($user, $target, $this->change(isFavorite: false));

        self::assertNull($this->readStateOrDefault($user, $target)->getFavoritedAt());
    }

    public function testKeepingStampsTheClocksNowAndUnkeepingClearsIt(): void
    {
        [$user, $target] = $this->seedGroup();
        $before = time();

        $this->applyChange($user, $target, $this->change(isKept: true));

        $keptAt = $this->readStateOrDefault($user, $target)->getKeptAt();
        self::assertNotNull($keptAt);
        self::assertGreaterThanOrEqual($before, $keptAt->getTimestamp());
        self::assertLessThanOrEqual(time(), $keptAt->getTimestamp());

        $this->applyChange($user, $target, $this->change(isKept: false));

        self::assertNull($this->readStateOrDefault($user, $target)->getKeptAt());
    }

    public function testFavoritingAgainKeepsTheFirstInstant(): void
    {
        [$user, $target] = $this->seedGroup();
        $first = new \DateTimeImmutable('2026-07-06 09:00:00');
        $this->persistMarks($user, $target, new EntryMarks($first, null, null));

        $this->applyChange($user, $target, $this->change(isFavorite: true));

        self::assertEquals($first, $this->readStateOrDefault($user, $target)->getFavoritedAt());
    }

    public function testFavoriteDoesNotMirror(): void
    {
        [$user, $target, $sibling] = $this->seedGroup();
        $row = $this->rows()->getRowForUser($user->requireId(), $target->requireId());

        $this->updater()->apply($user, $row, $this->change(isFavorite: true));

        self::assertTrue($this->readStateOrDefault($user, $target)->isFavorite());
        self::assertFalse($this->readStateOrDefault($user, $sibling)->isFavorite());
        self::assertNull($this->findPersistedState($user, $sibling));
    }

    public function testKeptDoesNotMirror(): void
    {
        [$user, $target, $sibling] = $this->seedGroup();
        $row = $this->rows()->getRowForUser($user->requireId(), $target->requireId());

        $this->updater()->apply($user, $row, $this->change(isKept: true));

        self::assertTrue($this->readStateOrDefault($user, $target)->isKept());
        self::assertFalse($this->readStateOrDefault($user, $sibling)->isKept());
        self::assertNull($this->findPersistedState($user, $sibling));
    }

    public function testSharingOneCopyDoesNotMarkTheSibling(): void
    {
        [$user, $target, $sibling] = $this->seedGroup();
        $row = $this->rows()->getRowForUser($user->requireId(), $target->requireId());

        $this->updater()->apply($user, $row, $this->change(isShared: true));

        self::assertNotNull($this->findSharedAt($user, $target));
        self::assertNull($this->findSharedAt($user, $sibling));
    }

    public function testSharingAgainMovesTheShareOnToTheNewInstant(): void
    {
        [$user, $target] = $this->seedGroup();
        $earlier = new \DateTimeImmutable('2026-01-01T00:00:00Z');
        $this->entityManager->getRepository(EntryShare::class)
            ->record($user->requireId(), $target->requireId(), $earlier);
        $sharedRow = $this->rows()->getRowForUser($user->requireId(), $target->requireId());

        $updated = $this->updater()->apply($user, $sharedRow, $this->change(isShared: true));

        self::assertNotNull($updated->sharedAt);
        self::assertGreaterThan($earlier, $updated->sharedAt);
    }

    public function testSharingWhileSharesAreNotRecordedKeepsTheEarlierShare(): void
    {
        [$user, $target] = $this->seedGroup();
        $this->updater()->apply(
            $user,
            $this->rows()->getRowForUser($user->requireId(), $target->requireId()),
            $this->change(isShared: true),
        );
        StoredUserSettings::sharing($this->entityManager, $user)->setRememberingShares(false);
        $sharedRow = $this->rows()->getRowForUser($user->requireId(), $target->requireId());

        $updated = $this->updater()->apply($user, $sharedRow, $this->change(isShared: true));

        self::assertEquals($this->findSharedAt($user, $target), $updated->sharedAt);
        self::assertNotNull($updated->sharedAt);
    }

    public function testUnfavouritingAndUnkeepingClearBothFlags(): void
    {
        [$user, $target] = $this->seedGroup();
        $row = $this->rows()->getRowForUser($user->requireId(), $target->requireId());
        $this->updater()->apply($user, $row, $this->change(isFavorite: true, isKept: true));

        $this->updater()->apply($user, $row, $this->change(isFavorite: false, isKept: false));

        self::assertFalse($this->readStateOrDefault($user, $target)->isFavorite());
        self::assertFalse($this->readStateOrDefault($user, $target)->isKept());
    }

    public function testKeepingAloneLeavesTheLikeAndTheFavorite(): void
    {
        [$user, $target] = $this->seedGroup();
        $likedAt = new \DateTimeImmutable('2026-07-06 09:00:00');
        $favoritedAt = new \DateTimeImmutable('2026-07-06 08:00:00');
        $this->persistMarks($user, $target, new EntryMarks($favoritedAt, null, $likedAt));
        $row = $this->rows()->getRowForUser($user->requireId(), $target->requireId());

        $this->updater()->apply($user, $row, $this->change(isKept: true));

        $marks = $this->readStateOrDefault($user, $target)->marks();
        self::assertEquals($favoritedAt, $marks->favoritedAt);
        self::assertTrue($marks->isKept());
        self::assertEquals($likedAt, $marks->likedAt);
    }

    public function testFavoritingAloneLeavesTheLikeAndKept(): void
    {
        [$user, $target] = $this->seedGroup();
        $likedAt = new \DateTimeImmutable('2026-07-06 09:00:00');
        $keptAt = new \DateTimeImmutable('2026-07-06 08:00:00');
        $this->persistMarks($user, $target, new EntryMarks(null, $keptAt, $likedAt));
        $row = $this->rows()->getRowForUser($user->requireId(), $target->requireId());

        $this->updater()->apply($user, $row, $this->change(isFavorite: true));

        $marks = $this->readStateOrDefault($user, $target)->marks();
        self::assertTrue($marks->isFavorite());
        self::assertEquals($keptAt, $marks->keptAt);
        self::assertEquals($likedAt, $marks->likedAt);
    }

    public function testViewedMirrorsToTheSubscribedSiblingAndImpliesHiddenThere(): void
    {
        [$user, $target, $sibling] = $this->seedGroup();
        $row = $this->rows()->getRowForUser($user->requireId(), $target->requireId());

        $this->updater()->apply($user, $row, $this->change(isViewed: true));

        self::assertTrue($this->readStateOrDefault($user, $target)->isViewed());
        self::assertTrue($this->readStateOrDefault($user, $sibling)->isViewed());
        // A viewed row is always hidden, on the mirrored copy too.
        self::assertTrue($this->readStateOrDefault($user, $sibling)->isHidden());
    }

    public function testReadReachesOnlyTheEntriesAtTheSameAddress(): void
    {
        [$user, $target, $sibling] = $this->seedGroup();
        $effectiveDate = new \DateTimeImmutable('2026-07-05T00:00:00Z');
        $stranger = new Entry(
            $sibling->getFeed(),
            'mirror-stranger',
            'https://news.example.com/other',
            'Other Article',
            $effectiveDate,
            $effectiveDate,
            'other-url-hash',
        );
        $this->entityManager->persist($stranger);
        $this->entityManager->flush();

        $this->applyChange($user, $target, $this->change(isHidden: true));

        self::assertTrue($this->readStateOrDefault($user, $sibling)->isHidden());
        self::assertNull($this->findPersistedState($user, $stranger));
    }

    public function testReadOfAnEntryWithoutItemOrAddressReachesNoOtherEntry(): void
    {
        [$user, $target, $sibling] = $this->seedGroup();
        $effectiveDate = new \DateTimeImmutable('2026-07-05T00:00:00Z');
        $lone = new Entry($target->getFeed(), 'mirror-lone', null, 'Lone', $effectiveDate, $effectiveDate);
        $this->entityManager->persist($lone);
        $this->entityManager->flush();

        $this->applyChange($user, $lone, $this->change(isHidden: true));

        self::assertTrue($this->readStateOrDefault($user, $lone)->isHidden());
        self::assertNull($this->findPersistedState($user, $sibling));
    }

    public function testToggleReadMarksTheCopy(): void
    {
        $user = $this->persistReader();
        $copies = LemmyPostCopies::persistPair($this->entityManager, $user);

        $this->applyChange($user, $copies->localCopy, $this->change(isHidden: true));

        self::assertTrue($this->readStateOrDefault($user, $copies->allCopy)->isHidden());
    }

    public function testToggleUnreadUnmarksTheCopy(): void
    {
        $user = $this->persistReader();
        $copies = LemmyPostCopies::persistPair($this->entityManager, $user);
        $this->applyChange($user, $copies->localCopy, $this->change(isHidden: true));

        $this->applyChange($user, $copies->localCopy, $this->change(isHidden: false));

        self::assertFalse($this->readStateOrDefault($user, $copies->localCopy)->isHidden());
        self::assertNotNull($this->findPersistedState($user, $copies->allCopy));
        self::assertFalse($this->readStateOrDefault($user, $copies->allCopy)->isHidden());
    }

    public function testArticleCopiesKeepUrlHashMirror(): void
    {
        [$user, $target, $sibling] = $this->seedGroup();
        $this->applyChange($user, $target, $this->change(isHidden: true));
        self::assertTrue($this->readStateOrDefault($user, $sibling)->isHidden());

        $this->applyChange($user, $target, $this->change(isHidden: false));

        self::assertFalse($this->readStateOrDefault($user, $sibling)->isHidden());
    }

    public function testALinkedCopyReachesOnlyItsItemNotItsAddress(): void
    {
        $user = $this->persistReader();
        $copies = LemmyPostCopies::persistPair($this->entityManager, $user);
        $published = new \DateTimeImmutable('2026-11-14T00:00:00Z');
        $linkedArticle = new Entry(
            $copies->local->getFeed(),
            'linked-article',
            'https://news.example.com/linked',
            'Linked',
            $published,
            $published,
            'linked-url-hash',
        );
        $item = $copies->localCopy->getCanonicalItem();
        self::assertNotNull($item);
        $linkedArticle->linkTo($item);
        $unlinkedArticle = new Entry(
            $copies->all->getFeed(),
            'unlinked-article',
            'https://news.example.com/linked',
            'Unlinked',
            $published,
            $published,
            'linked-url-hash',
        );
        $this->entityManager->persist($linkedArticle);
        $this->entityManager->persist($unlinkedArticle);
        $this->entityManager->flush();

        $this->applyChange($user, $linkedArticle, $this->change(isHidden: true));

        self::assertTrue($this->readStateOrDefault($user, $copies->localCopy)->isHidden());
        self::assertTrue($this->readStateOrDefault($user, $copies->allCopy)->isHidden());
        self::assertNull($this->findPersistedState($user, $unlinkedArticle));
    }

    private function persistMarks(User $user, Entry $entry, EntryMarks $marks): void
    {
        $state = new EntryState($user, $entry);
        $state->replaceMarks($marks);
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }

    private function persistReader(): User
    {
        $user = new User('copies@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    public function testClearingTheLastFlagOfASavedPostDeletesIt(): void
    {
        [$user, $saved] = $this->seedSavedPost();

        $updated = $this->applyChange($user, $saved, $this->change(isFavorite: false, isKept: false));

        self::assertTrue($updated->isDeleted);
        self::assertFalse($this->isEntryStored($saved));
    }

    public function testUnfavouritingASavedPostThatIsDiscardedRecordsReaderWide(): void
    {
        [$user, $saved] = $this->seedSavedPost();

        $this->applyChange($user, $saved, $this->change(isFavorite: false, isKept: false));

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testASavedPostStillKeptStays(): void
    {
        [$user, $saved] = $this->seedSavedPost();

        $updated = $this->applyChange($user, $saved, $this->change(isFavorite: false));

        self::assertFalse($updated->isDeleted);
        self::assertTrue($this->isEntryStored($saved));
    }

    public function testASavedPostStillSharedGoesWithItsLastMark(): void
    {
        [$user, $saved] = $this->seedSavedPost();
        $this->entityManager->getRepository(EntryShare::class)
            ->record($user->requireId(), $saved->requireId(), new \DateTimeImmutable('2026-07-06T00:00:00Z'));

        $updated = $this->applyChange($user, $saved, $this->change(isFavorite: false, isKept: false));

        self::assertTrue($updated->isDeleted);
        self::assertFalse($this->isEntryStored($saved));
    }

    public function testReadingAnUnflaggedSavedPostLeavesItToThePrune(): void
    {
        [$user, $saved] = $this->seedSavedEntry();

        $updated = $this->applyChange($user, $saved, $this->change(isViewed: true));

        self::assertFalse($updated->isDeleted);
        self::assertTrue($this->isEntryStored($saved));
    }

    public function testClearingTheLastFlagOfAnOrdinaryPostKeepsIt(): void
    {
        [$user, $target] = $this->seedGroup();
        $this->applyChange($user, $target, $this->change(isKept: true));

        $updated = $this->applyChange($user, $target, $this->change(isKept: false));

        self::assertFalse($updated->isDeleted);
        self::assertTrue($this->isEntryStored($target));
    }

    /** @return array{User, Entry} a favourite and kept post in the user's "Saved articles" */
    private function seedSavedPost(): array
    {
        [$user, $saved] = $this->seedSavedEntry();
        $this->applyChange($user, $saved, $this->change(isFavorite: true, isKept: true));

        return [$user, $saved];
    }

    /** @return array{User, Entry} */
    private function seedSavedEntry(): array
    {
        $user = new User('saved@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $savedFeeds = self::getContainer()->get(SavedFeeds::class);
        self::assertInstanceOf(SavedFeeds::class, $savedFeeds);
        $feed = $savedFeeds->ensureSubscription($user, null)->getFeed();
        $saved = SavedPostFixtures::entry($this->entityManager, $feed, 'saved-post', 'https://news.example.com/saved');

        return [$user, $saved];
    }

    private function isEntryStored(Entry $entry): bool
    {
        $this->entityManager->clear();

        return null !== $this->entityManager->find(Entry::class, $entry->requireId());
    }

    private function applyChange(User $user, Entry $entry, EntryStateChangeModel $change): UpdatedEntryStateModel
    {
        return $this->updater()->apply(
            $user,
            $this->rows()->getRowForUser($user->requireId(), $entry->requireId()),
            $change,
        );
    }
}
