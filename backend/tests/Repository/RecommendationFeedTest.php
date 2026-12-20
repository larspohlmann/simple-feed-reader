<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\RecommendationEngineKind;
use App\Enum\RunStatus;
use App\Pagination\RecommendationCursor;
use App\Repository\ForYouFeedQuery;
use App\Repository\RecommendationItemRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\StateMarks;

final class RecommendationFeedTest extends DbTestCase
{
    private User $user;
    private Feed $feed;
    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('reader@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);

        $this->feed = new Feed('https://example.com/feed.xml');
        $this->feed->setTitle('Example');
        $this->entityManager->persist($this->feed);

        $this->subscription = new Subscription(
            $this->user,
            $this->feed,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
        );
        $this->entityManager->persist($this->subscription);

        $this->entityManager->flush();
    }

    private function entry(string $guid): Entry
    {
        $createdAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $entry = new Entry(
            $this->feed,
            $guid,
            'https://example.com/' . $guid,
            'Title ' . $guid,
            $createdAt,
            $createdAt,
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function seedRun(User $user, RunStatus $status): RecommendationRun
    {
        $run = new RecommendationRun($user, new \DateTimeImmutable('2026-08-07T09:00:00Z'));

        if ($status !== RunStatus::Pending) {
            $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        }

        if ($status === RunStatus::Completed) {
            $run->complete(new \DateTimeImmutable('2026-08-07T09:05:00Z'));
        }

        $this->entityManager->persist($run);
        $this->entityManager->flush();

        return $run;
    }

    private function item(RecommendationRun $run, Entry $entry, int $position, string $reason): RecommendationItem
    {
        $item = new RecommendationItem($run, $entry, $position, $reason);
        $this->entityManager->persist($item);
        $this->entityManager->flush();

        return $item;
    }

    private function repository(): RecommendationItemRepository
    {
        $repository = $this->entityManager->getRepository(RecommendationItem::class);
        self::assertInstanceOf(RecommendationItemRepository::class, $repository);

        return $repository;
    }

    public function testDedupesToNewestRunAndHidesUnfinishedOrForeignRuns(): void
    {
        $entryA = $this->entry('a');
        $entryB = $this->entry('b');
        $entryC = $this->entry('c');
        $entryD = $this->entry('d');

        $run1 = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run1, $entryA, 1, 'run1 reason a');
        $this->item($run1, $entryB, 2, 'run1 reason b');

        $run2 = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run2, $entryB, 1, 'run2 reason b');
        $this->item($run2, $entryC, 2, 'run2 reason c');

        $runningRun = $this->seedRun($this->user, RunStatus::Running);
        $this->item($runningRun, $entryD, 1, 'running reason d');

        $stranger = new User('stranger@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($stranger);
        $strangerFeed = new Feed('https://stranger.example.com/feed.xml');
        $this->entityManager->persist($strangerFeed);
        $this->entityManager->persist(
            new Subscription($stranger, $strangerFeed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );
        $this->entityManager->flush();
        $strangerCreatedAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $strangerEntry = new Entry(
            $strangerFeed,
            'stranger-entry',
            'https://stranger.example.com/1',
            'Stranger',
            $strangerCreatedAt,
            $strangerCreatedAt,
        );
        $this->entityManager->persist($strangerEntry);
        $this->entityManager->flush();
        $strangerRun = $this->seedRun($stranger, RunStatus::Completed);
        $this->item($strangerRun, $strangerEntry, 1, 'stranger reason');

        $rows = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 50), null);

        self::assertCount(3, $rows);
        self::assertSame('b', $rows[0]->row->entry->getGuid());
        self::assertSame($run2->getId(), $rows[0]->runId);
        self::assertSame(1, $rows[0]->position);
        self::assertSame('run2 reason b', $rows[0]->reason);
        self::assertSame('c', $rows[1]->row->entry->getGuid());
        self::assertSame('a', $rows[2]->row->entry->getGuid());
        self::assertSame($run1->getId(), $rows[2]->runId);

        foreach ($rows as $row) {
            self::assertNotSame('d', $row->row->entry->getGuid());
            self::assertNotSame('stranger-entry', $row->row->entry->getGuid());
        }
    }

    public function testRowCarriesTheRunGenerationTime(): void
    {
        $entryA = $this->entry('a');
        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $entryA, 1, 'reason a');

        $rows = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 20), null);

        self::assertCount(1, $rows);
        self::assertEquals(
            new \DateTimeImmutable('2026-08-07T09:05:00Z'),
            $rows[0]->runGeneratedAt,
        );
    }

    public function testARowReadsItsCanonicalItemWithoutAQueryOfItsOwn(): void
    {
        $item = CanonicalItems::buildItem(CanonicalItemKind::Lemmy, 'https://lemmy.world/post/7');
        $item->recordCommentCount(5);
        $this->entityManager->persist($item);
        $entry = $this->entry('linked');
        $entry->linkTo($item);
        $this->item($this->seedRun($this->user, RunStatus::Completed), $entry, 1, 'reason');
        $this->entityManager->clear();

        $rows = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 20), null);
        /** @var QueryRecorder $recorder */
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        $recorder->reset();

        self::assertCount(1, $rows);
        self::assertSame(5, $rows[0]->row->entry->selectDiscussionCounts()->getCommentCount());
        self::assertSame([], $recorder->queries());
    }

    public function testCarriesFlagsAndFoldsTheWatermark(): void
    {
        $entryOld = $this->entry('old');
        $favoriteEntry = $this->entry('fav');
        $entryKept = $this->entry('kept');
        $entryViewed = $this->entry('viewed');
        $watermark = new \DateTimeImmutable('2026-08-07T00:00:00Z');
        $this->subscription->setMarkedReadUntil($watermark);
        $this->entityManager->flush();

        $favoriteState = new EntryState($this->user, $favoriteEntry);
        StateMarks::markFavorite($favoriteState);
        $keptState = new EntryState($this->user, $entryKept);
        StateMarks::markKept($keptState);
        $viewedState = new EntryState($this->user, $entryViewed);
        $viewedState->markViewed(new \DateTimeImmutable('2026-08-07T10:00:00Z'));
        $this->entityManager->persist($favoriteState);
        $this->entityManager->persist($keptState);
        $this->entityManager->persist($viewedState);
        $this->entityManager->flush();

        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $entryOld, 1, 'reason old');
        $this->item($run, $favoriteEntry, 2, 'reason fav');
        $this->item($run, $entryKept, 3, 'reason kept');
        $this->item($run, $entryViewed, 4, 'reason viewed');

        $rows = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 50), null);
        $byGuid = [];
        foreach ($rows as $row) {
            $byGuid[$row->row->entry->getGuid()] = $row;
        }

        // The entry's effectiveDate (2026-07-01) falls under the watermark
        // (2026-08-07), so with no explicit EntryState it reads as read.
        self::assertTrue($byGuid['old']->row->marks->isHidden);
        self::assertSame(
            $watermark->getTimestamp(),
            $byGuid['old']->row->markedReadUntil?->getTimestamp(),
        );
        self::assertSame('reason old', $byGuid['old']->reason);
        self::assertFalse($byGuid['old']->row->marks->isFavorite());
        self::assertFalse($byGuid['old']->row->marks->isKept());
        self::assertFalse($byGuid['old']->row->marks->isViewed());

        self::assertTrue($byGuid['fav']->row->marks->isFavorite());
        self::assertFalse($byGuid['fav']->row->marks->isKept());

        self::assertTrue($byGuid['kept']->row->marks->isKept());
        self::assertFalse($byGuid['kept']->row->marks->isFavorite());

        self::assertTrue($byGuid['viewed']->row->marks->isViewed());
        self::assertFalse($byGuid['old']->row->marks->isViewed());

        self::assertSame($this->subscription->getId(), $byGuid['old']->row->subscription->id);
        self::assertSame('Example', $byGuid['old']->row->subscription->title);
    }

    public function testALocallyLikedPickHydratesTheLikeMark(): void
    {
        $likedEntry = $this->entry('liked');
        $plainEntry = $this->entry('plain');
        $likedState = new EntryState($this->user, $likedEntry);
        StateMarks::markLiked($likedState, new \DateTimeImmutable('2026-11-27T10:00:00Z'));
        $this->entityManager->persist($likedState);
        $this->entityManager->flush();
        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $likedEntry, 1, 'reason liked');
        $this->item($run, $plainEntry, 2, 'reason plain');

        $rows = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 50), null);

        $likes = [];
        foreach ($rows as $row) {
            $likes[$row->row->entry->getGuid()] = $row->row->marks->isLiked;
        }
        self::assertEquals(['liked' => true, 'plain' => false], $likes);
    }

    public function testUnreadOnlyDropsEveryPickTheReaderHasAlreadyRead(): void
    {
        $unread = $this->entry('unread');
        $hidden = $this->entry('hidden');
        $unreadAgain = $this->entry('explicitly-unread');

        $hiddenState = new EntryState($this->user, $hidden);
        $hiddenState->hide(new \DateTimeImmutable('2026-08-07T10:00:00Z'));
        $this->entityManager->persist($hiddenState);
        // An explicit unread row beats the watermark below, exactly as it does
        // in the main list — that is what UnreadDql's first clause is for.
        $unreadState = new EntryState($this->user, $unreadAgain);
        $unreadState->markUnread();
        $this->entityManager->persist($unreadState);
        $this->subscription->setMarkedReadUntil(new \DateTimeImmutable('2026-08-07T00:00:00Z'));
        $this->entityManager->flush();

        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $unread, 1, 'reason unread');
        $this->item($run, $hidden, 2, 'reason hidden');
        $this->item($run, $unreadAgain, 3, 'reason explicitly unread');

        $rows = $this->repository()->listForYou(
            new ForYouFeedQuery($this->user, null, 50, unreadOnly: true),
            null,
        );

        // 'unread' has no state row and an effectiveDate under the watermark,
        // so the watermark reads it as read and it drops out with 'hidden'.
        self::assertSame(
            ['explicitly-unread'],
            array_map(static fn ($row) => $row->row->entry->getGuid(), $rows),
        );
    }

    public function testWithoutTheUnreadFilterEveryPickStays(): void
    {
        $unread = $this->entry('unread');
        $hidden = $this->entry('hidden');
        $hiddenState = new EntryState($this->user, $hidden);
        $hiddenState->hide(new \DateTimeImmutable('2026-08-07T10:00:00Z'));
        $this->entityManager->persist($hiddenState);
        $this->entityManager->flush();

        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $unread, 1, 'reason unread');
        $this->item($run, $hidden, 2, 'reason hidden');

        $rows = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 50), null);

        self::assertCount(2, $rows);
    }

    public function testUnreadEntryIdsForYouSkipsReadPicksAndRunsThatFinishedTooLate(): void
    {
        $unread = $this->entry('unread');
        $read = $this->entry('read');
        $tooLate = $this->entry('too-late');

        $readState = new EntryState($this->user, $read);
        $readState->hide(new \DateTimeImmutable('2026-08-07T10:00:00Z'));
        $this->entityManager->persist($readState);
        $this->entityManager->flush();

        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $unread, 1, 'reason unread');
        $this->item($run, $read, 2, 'reason read');

        $laterRun = $this->completedRunAt('2026-08-07T11:00:00Z');
        $this->item($laterRun, $tooLate, 1, 'reason too late');

        $ids = $this->repository()->unreadEntryIdsForYou(
            $this->user->requireId(),
            new \DateTimeImmutable('2026-08-07T10:30:00Z'),
        );

        self::assertSame([$unread->requireId()], $ids);
    }

    /** A completed run stamped at a time this test chooses — `seedRun` fixes
     *  one, and the mark-read cut-off is a question about that stamp. */
    private function completedRunAt(string $completedAt): RecommendationRun
    {
        $run = new RecommendationRun($this->user, new \DateTimeImmutable('2026-08-07T09:00:00Z'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable($completedAt));
        $this->entityManager->persist($run);
        $this->entityManager->flush();

        return $run;
    }

    public function testSubscriptionTitleFallsBackToCustomTitleThenFeedTitle(): void
    {
        $customFeed = new Feed('https://custom.example.com/feed.xml');
        $customFeed->setTitle('Underlying Feed Title');
        $this->entityManager->persist($customFeed);
        $customSubscription = new Subscription(
            $this->user,
            $customFeed,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
        );
        $customSubscription->setCustomTitle('My Custom Title');
        $this->entityManager->persist($customSubscription);
        $customCreatedAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $customEntry = new Entry(
            $customFeed,
            'custom-titled',
            'https://custom.example.com/1',
            'Custom',
            $customCreatedAt,
            $customCreatedAt,
        );
        $this->entityManager->persist($customEntry);
        $this->entityManager->flush();

        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $customEntry, 1, 'reason custom');

        $rows = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 50), null);
        self::assertCount(1, $rows);
        self::assertSame('My Custom Title', $rows[0]->row->subscription->title);
    }

    public function testSubscriptionTitleFallsBackToFeedUrlWhenNothingElseIsSet(): void
    {
        $untitledFeed = new Feed('https://untitled.example.com/feed.xml');
        $this->entityManager->persist($untitledFeed);
        $untitledSubscription = new Subscription(
            $this->user,
            $untitledFeed,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
        );
        $this->entityManager->persist($untitledSubscription);
        $untitledCreatedAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $untitledEntry = new Entry(
            $untitledFeed,
            'untitled',
            'https://untitled.example.com/1',
            'Untitled',
            $untitledCreatedAt,
            $untitledCreatedAt,
        );
        $this->entityManager->persist($untitledEntry);
        $this->entityManager->flush();

        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $untitledEntry, 1, 'reason untitled');

        $rows = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 50), null);
        self::assertCount(1, $rows);
        self::assertSame('https://untitled.example.com/feed.xml', $rows[0]->row->subscription->title);
    }

    public function testLimitIsClampedToAtLeastOne(): void
    {
        $entryA = $this->entry('a');
        $entryB = $this->entry('b');

        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $entryA, 1, 'reason a');
        $this->item($run, $entryB, 2, 'reason b');

        $rows = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 0), null);
        self::assertCount(1, $rows);
    }

    public function testCursorReturnsTheSecondPage(): void
    {
        $entryA = $this->entry('a');
        $entryB = $this->entry('b');
        $entryC = $this->entry('c');

        $run1 = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run1, $entryA, 1, 'reason a');

        $run2 = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run2, $entryB, 1, 'reason b');
        $this->item($run2, $entryC, 2, 'reason c');

        $page1 = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 2), null);
        self::assertCount(2, $page1);
        self::assertSame('b', $page1[0]->row->entry->getGuid());
        self::assertSame('c', $page1[1]->row->entry->getGuid());

        $cursor = new RecommendationCursor($page1[1]->runId, $page1[1]->position);
        $page2 = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 2), $cursor);
        self::assertCount(1, $page2);
        self::assertSame('a', $page2[0]->row->entry->getGuid());
    }

    public function testUnsubscribingHidesItsItems(): void
    {
        $entry = $this->entry('gone');
        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $entry, 1, 'reason gone');

        $this->entityManager->remove($this->subscription);
        $this->entityManager->flush();

        $rows = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 50), null);
        self::assertCount(0, $rows);
    }

    public function testFeedExcludedFromForYouDropsFromListAndCount(): void
    {
        $entryA = $this->entry('a');

        $excludedFeed = new Feed('https://excluded.example.com/feed.xml');
        $this->entityManager->persist($excludedFeed);
        $excludedSubscription = new Subscription(
            $this->user,
            $excludedFeed,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
        );
        $excludedSubscription->changeInclusions(new InclusionChange(forYou: false));
        $this->entityManager->persist($excludedSubscription);
        $excludedCreatedAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $entryB = new Entry(
            $excludedFeed,
            'b',
            'https://excluded.example.com/b',
            'Title b',
            $excludedCreatedAt,
            $excludedCreatedAt,
        );
        $this->entityManager->persist($entryB);
        $this->entityManager->flush();

        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $entryA, 1, 'reason a');
        $this->item($run, $entryB, 2, 'reason b');

        $rows = $this->repository()->listForYou(new ForYouFeedQuery($this->user, null, 50), null);
        self::assertCount(1, $rows);
        self::assertSame('a', $rows[0]->row->entry->getGuid());

        self::assertSame(1, $this->repository()->countForYou($this->user->requireId()));
    }

    public function testCountForYouIncludingReadCountsReadPicksToo(): void
    {
        $unread = $this->entry('unread');
        $read = $this->entry('read');
        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $unread, 1, 'reason unread');
        $this->item($run, $read, 2, 'reason read');
        $readState = new EntryState($this->user, $read);
        $readState->hide(new \DateTimeImmutable('2026-08-07T10:00:00Z'));
        $this->entityManager->persist($readState);
        $this->entityManager->flush();

        self::assertSame(1, $this->repository()->countForYou($this->user->requireId()));
        self::assertSame(2, $this->repository()->countForYouIncludingRead($this->user->requireId()));
    }

    public function testCountForYouCountsUnreadPicksOnly(): void
    {
        $unread = $this->entry('unread');
        $hidden = $this->entry('hidden');
        $underWatermark = $this->entry('under-watermark');

        // An explicit unread row beats the watermark below, so 'unread' is the
        // one pick the count must keep.
        $unreadState = new EntryState($this->user, $unread);
        $unreadState->markUnread();
        $this->entityManager->persist($unreadState);
        $hiddenState = new EntryState($this->user, $hidden);
        $hiddenState->hide(new \DateTimeImmutable('2026-08-07T10:00:00Z'));
        $this->entityManager->persist($hiddenState);
        // 'under-watermark' keeps its 2026-07-01 effectiveDate and gets no state
        // row, so only the subscription watermark can read it as read.
        $this->subscription->setMarkedReadUntil(new \DateTimeImmutable('2026-08-07T00:00:00Z'));
        $this->entityManager->flush();

        $run = $this->seedRun($this->user, RunStatus::Completed);
        $this->item($run, $unread, 1, 'reason unread');
        $this->item($run, $hidden, 2, 'reason hidden');
        $this->item($run, $underWatermark, 3, 'reason under watermark');

        self::assertSame(1, $this->repository()->countForYou($this->user->requireId()));
    }
}
