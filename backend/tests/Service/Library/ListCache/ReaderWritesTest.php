<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Enum\ListCacheStore;
use App\Enum\UserChangeKind;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Library\ListCache\DeclaredWrites;
use App\Service\Library\ListCache\ReaderWrites;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\SeedsUsers;

final class ReaderWritesTest extends DbTestCase
{
    use SeedsUsers;
    use SwitchesListCache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
    }

    public function testUpToTheThresholdReadStatesAreRecordedAsEntryStates(): void
    {
        $userId = $this->user('writes-threshold@example.com')->requireId();

        $this->readerWrites()->recordReadStates($userId, $this->hiddenStates(ReaderWrites::MAX_PATCHED_STATES));

        self::assertSame(
            array_fill(0, ReaderWrites::MAX_PATCHED_STATES, UserChangeKind::EntryState),
            $this->collectRecordedKinds($userId),
        );
        self::assertSame([], $this->marks()->takeDirtyUsers());
    }

    public function testAboveTheThresholdOneReaderWideChangeIsRecordedInstead(): void
    {
        $userId = $this->user('writes-above@example.com')->requireId();

        $this->readerWrites()->recordReadStates($userId, $this->hiddenStates(ReaderWrites::MAX_PATCHED_STATES + 1));

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($userId));
        self::assertSame([$userId], $this->marks()->takeDirtyUsers());
    }

    public function testAMarkUnreadMarksTheReaderDirty(): void
    {
        $userId = $this->user('writes-unread@example.com')->requireId();

        $this->readerWrites()->recordReadStates($userId, [new RecordedEntryStateModel(7, false, null)]);

        self::assertSame([UserChangeKind::EntryState], $this->collectRecordedKinds($userId));
        self::assertSame([$userId], $this->marks()->takeDirtyUsers());
    }

    public function testRecordingReaderWideMarksTheReaderDirty(): void
    {
        $userId = $this->user('writes-wide@example.com')->requireId();

        $this->readerWrites()->recordReaderWide($userId);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($userId));
        self::assertSame([$userId], $this->marks()->takeDirtyUsers());
        self::assertTrue($this->declaredWrites()->hasStaleViews());
    }

    public function testAMarkUnreadNotesStaleViews(): void
    {
        $userId = $this->user('writes-unread-stale@example.com')->requireId();

        $this->readerWrites()->recordReadStates($userId, [
            new RecordedEntryStateModel(7, true, null),
            new RecordedEntryStateModel(8, false, null),
        ]);

        self::assertTrue($this->declaredWrites()->hasStaleViews());
    }

    public function testAReadOnlyBatchNotesNothing(): void
    {
        $userId = $this->user('writes-read-only@example.com')->requireId();

        $this->readerWrites()->recordReadStates($userId, [
            new RecordedEntryStateModel(7, true, null),
            new RecordedEntryStateModel(8, null, true),
        ]);

        self::assertFalse($this->declaredWrites()->hasStaleViews());
    }

    private function declaredWrites(): DeclaredWrites
    {
        $declaredWrites = self::getContainer()->get(DeclaredWrites::class);
        self::assertInstanceOf(DeclaredWrites::class, $declaredWrites);

        return $declaredWrites;
    }

    private function readerWrites(): ReaderWrites
    {
        $readerWrites = self::getContainer()->get(ReaderWrites::class);
        self::assertInstanceOf(ReaderWrites::class, $readerWrites);

        return $readerWrites;
    }

    /** @return list<RecordedEntryStateModel> */
    private function hiddenStates(int $count): array
    {
        return array_map(
            static fn (int $entryId): RecordedEntryStateModel => new RecordedEntryStateModel($entryId, true, null),
            range(1, $count),
        );
    }
}
