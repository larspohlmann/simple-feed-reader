<?php

declare(strict_types=1);

namespace App\Tests\Service\Foundation\UserChanges;

use App\Entity\UserChange;
use App\Enum\UserChangeKind;
use App\Repository\UserChangeRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\Model\UserChangeModel;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Service\Library\ListCache\ListCachePool;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;
use Symfony\Component\Clock\MockClock;

final class UserChangesTest extends DbTestCase
{
    use SeedsUsers;

    private MockClock $clock;
    private UserChanges $changes;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new MockClock('2026-12-09T10:00:00Z');
        $repository = self::getContainer()->get(UserChangeRepository::class);
        self::assertInstanceOf(UserChangeRepository::class, $repository);
        $this->changes = new UserChanges($repository, new NaiveUtcClock($this->clock));
    }

    public function testAReaderWithNoChangesHasLatestIdZero(): void
    {
        $userId = $this->user('changes-none@example.com')->requireId();

        self::assertSame(0, $this->changes->findLatestId($userId));
    }

    public function testRecordedChangesComeBackInOrderAfterTheStamp(): void
    {
        $userId = $this->user('changes-order@example.com')->requireId();
        $this->changes->recordEntryStates($userId, [
            new RecordedEntryStateModel(10, true, null),
            new RecordedEntryStateModel(11, null, true),
        ]);
        $stamp = $this->changes->findLatestId($userId);
        $this->changes->recordReaderWide($userId);

        $log = $this->changes->findSince($userId, 0);

        self::assertSame(
            [UserChangeKind::EntryState, UserChangeKind::EntryState, UserChangeKind::ReaderWide],
            array_map(static fn (UserChangeModel $change): UserChangeKind => $change->kind, $log->changes),
        );
        self::assertEquals(
            [10 => new RecordedEntryStateModel(10, true, null), 11 => new RecordedEntryStateModel(11, null, true)],
            $log->collectEntryStates(),
        );
        $afterStamp = $this->changes->findSince($userId, $stamp);
        self::assertCount(1, $afterStamp->changes);
        self::assertSame(UserChangeKind::ReaderWide, $afterStamp->changes[0]->kind);
        self::assertSame('unclassified', UserChangeKind::ReaderWide->value);
        self::assertSame($stamp + 1, $afterStamp->changes[0]->id);
    }

    public function testRecordingNoEntryStatesWritesNothing(): void
    {
        $userId = $this->user('changes-noop@example.com')->requireId();

        $this->changes->recordEntryStates($userId, []);

        self::assertTrue($this->changes->findSince($userId, 0)->isEmpty());
    }

    public function testAnotherReadersChangesAreNotSeen(): void
    {
        $reader = $this->user('changes-reader@example.com')->requireId();
        $other = $this->user('changes-other@example.com')->requireId();
        $this->changes->recordReaderWide($other);
        $this->changes->recordEntryStates($other, [new RecordedEntryStateModel(1, true, null)]);

        self::assertTrue($this->changes->findSince($reader, 0)->isEmpty());
        self::assertSame(0, $this->changes->findLatestId($reader));
        self::assertGreaterThan(0, $this->changes->findLatestId($other));
    }

    public function testPruningDropsOnlyChangesOlderThanTheCutoff(): void
    {
        $userId = $this->user('changes-prune@example.com')->requireId();
        $this->changes->recordReaderWide($userId);
        $this->clock->modify('+1 day');
        $this->changes->recordEntryStates($userId, [new RecordedEntryStateModel(7, null, true)]);

        $pruned = $this->changes->pruneOlderThan(new \DateTimeImmutable('2026-12-09T22:00:00Z'));

        self::assertSame(1, $pruned);
        $kept = $this->changes->findSince($userId, 0)->changes;
        self::assertCount(1, $kept);
        self::assertSame(UserChangeKind::EntryState, $kept[0]->kind);
    }

    public function testPruningWithNothingYoungEnoughDropsEverythingOlder(): void
    {
        $userId = $this->user('changes-prune-all@example.com')->requireId();
        $this->changes->recordReaderWide($userId);

        self::assertSame(1, $this->changes->pruneOlderThan(new \DateTimeImmutable('2026-12-10T00:00:00Z')));
        self::assertTrue($this->changes->findSince($userId, 0)->isEmpty());
    }

    public function testPruningWithNothingOldEnoughDropsNothing(): void
    {
        $userId = $this->user('changes-prune-none@example.com')->requireId();
        $this->changes->recordReaderWide($userId);

        self::assertSame(0, $this->changes->pruneOlderThan(new \DateTimeImmutable('2026-12-09T09:00:00Z')));
        self::assertCount(1, $this->changes->findSince($userId, 0)->changes);
    }

    public function testPruningExpiredDropsChangesOlderThanTheRetention(): void
    {
        $userId = $this->user('changes-prune-expired@example.com')->requireId();
        $this->changes->recordReaderWide($userId);
        $this->clock->modify('+1 second');
        $this->changes->recordReaderWide($userId);

        $this->clock->modify(\sprintf('+%d seconds', UserChanges::RETENTION_SECONDS));

        self::assertSame(1, $this->changes->pruneExpired());
        self::assertCount(1, $this->changes->findSince($userId, 0)->changes);
    }

    public function testRetentionOutlivesTheLongestCachedPage(): void
    {
        self::assertGreaterThan(ListCachePool::LIFETIME_SECONDS, UserChanges::RETENTION_SECONDS);
    }

    public function testDeletingTheUserDeletesTheirChanges(): void
    {
        $user = $this->user('changes-delete@example.com');
        $userId = $user->requireId();
        $this->changes->recordReaderWide($userId);

        $this->entityManager->remove($user);
        $this->entityManager->flush();

        self::assertTrue($this->changes->findSince($userId, 0)->isEmpty());
    }

    public function testCreatedAtIsStoredAsNaiveUtc(): void
    {
        $userId = $this->user('changes-utc@example.com')->requireId();
        $repository = self::getContainer()->get(UserChangeRepository::class);
        self::assertInstanceOf(UserChangeRepository::class, $repository);
        $offsetChanges = new UserChanges($repository, new NaiveUtcClock(new MockClock('2026-12-09T10:00:00+02:00')));
        $offsetChanges->recordReaderWide($userId);

        $this->entityManager->clear();
        $stored = $this->entityManager->find(UserChange::class, $this->changes->findLatestId($userId));

        self::assertInstanceOf(UserChange::class, $stored);
        self::assertSame('2026-12-09 08:00:00', $stored->getCreatedAt()->format('Y-m-d H:i:s'));
    }
}
