<?php

declare(strict_types=1);

namespace App\Tests\Service\Foundation\UserChanges\Model;

use App\Enum\UserChangeKind;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\Model\UserChangeLogModel;
use App\Service\Foundation\UserChanges\Model\UserChangeModel;
use PHPUnit\Framework\TestCase;

final class UserChangeLogModelTest extends TestCase
{
    public function testAnEmptyLogIsEmptyAndHoldsOnlyAnyKind(): void
    {
        $log = new UserChangeLogModel([]);

        self::assertTrue($log->isEmpty());
        self::assertTrue($log->hasOnly(UserChangeKind::EntryState));
    }

    public function testOneUnclassifiedChangeMeansNotOnlyEntryStates(): void
    {
        $log = new UserChangeLogModel([
            $this->entryStateChange(1, 5, true, null),
            new UserChangeModel(2, UserChangeKind::Unclassified, null),
        ]);

        self::assertFalse($log->isEmpty());
        self::assertFalse($log->hasOnly(UserChangeKind::EntryState));
    }

    public function testOnlyEntryStatesHoldOnlyEntryStates(): void
    {
        $log = new UserChangeLogModel([$this->entryStateChange(1, 5, true, null)]);

        self::assertTrue($log->hasOnly(UserChangeKind::EntryState));
    }

    public function testAnEntryStateWithoutAReadableStateIsNotOnlyEntryStates(): void
    {
        $log = new UserChangeLogModel([
            $this->entryStateChange(1, 5, true, null),
            new UserChangeModel(2, UserChangeKind::EntryState, null),
        ]);

        self::assertFalse($log->hasOnly(UserChangeKind::EntryState));
    }

    public function testAnEntryStateWithNoFlagIsNotOnlyEntryStates(): void
    {
        $log = new UserChangeLogModel([
            $this->entryStateChange(1, 5, true, null),
            new UserChangeModel(2, UserChangeKind::EntryState, RecordedEntryStateModel::fromPayload(6, [])),
        ]);

        self::assertFalse($log->hasOnly(UserChangeKind::EntryState));
    }

    public function testEntryStatesFoldInIdOrderFieldByField(): void
    {
        $log = new UserChangeLogModel([
            $this->entryStateChange(1, 5, true, null),
            $this->entryStateChange(2, 5, null, true),
            $this->entryStateChange(3, 5, false, null),
            $this->entryStateChange(4, 6, true, null),
        ]);

        self::assertEquals(
            [5 => new RecordedEntryStateModel(5, false, true), 6 => new RecordedEntryStateModel(6, true, null)],
            $log->collectEntryStates(),
        );
    }

    private function entryStateChange(int $id, int $entryId, ?bool $isHidden, ?bool $isViewed): UserChangeModel
    {
        return new UserChangeModel(
            $id,
            UserChangeKind::EntryState,
            new RecordedEntryStateModel($entryId, $isHidden, $isViewed),
        );
    }
}
