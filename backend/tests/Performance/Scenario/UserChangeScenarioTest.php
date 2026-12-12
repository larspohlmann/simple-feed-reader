<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;

final class UserChangeScenarioTest extends PerfTestCase
{
    private const string FIND_LATEST_ID = 'UserChangeRepository::findLatestId';
    private const string DELETE_OLDER_THAN = 'UserChangeRepository::deleteOlderThan';
    private const int CHANGES_OF_THE_READER = 20;
    private const int CHANGES_PER_OTHER_READER = 1500;

    protected function tearDown(): void
    {
        $this->entityManager->getConnection()->executeStatement('DELETE FROM user_change');

        parent::tearDown();
    }

    public function testReadingTheChangesOfOneReader(): void
    {
        $changes = $this->service(UserChanges::class);
        $userId = $this->mainUser()->requireId();
        $changes->recordEntryStates($userId, self::buildEntryStates(self::CHANGES_OF_THE_READER));
        $changes->recordReaderWide($userId);
        foreach ($this->seededIds()->findOtherUserIds($userId) as $otherUserId) {
            $changes->recordEntryStates($otherUserId, self::buildEntryStates(self::CHANGES_PER_OTHER_READER));
        }

        $this->assertScenario(
            ScenarioKind::Request,
            static function () use ($changes, $userId): void {
                $changes->findSince($userId, $changes->findLatestId($userId) - 1);
            },
            new PlanPin(self::FIND_LATEST_ID, 'user_change', 'idx_user_change_user'),
        );
    }

    public function testPruningTheLog(): void
    {
        $changes = $this->service(UserChanges::class);
        $changes->recordReaderWide($this->mainUser()->requireId());
        $cutoff = $this->now()->modify('-1 day');

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => $changes->pruneOlderThan($cutoff),
            new PlanPin(self::DELETE_OLDER_THAN, 'user_change', 'PRIMARY'),
        );
    }

    /** @return list<RecordedEntryStateModel> */
    private static function buildEntryStates(int $count): array
    {
        return array_map(
            static fn (int $entryId): RecordedEntryStateModel => new RecordedEntryStateModel($entryId, null, true),
            range(1, $count),
        );
    }
}
