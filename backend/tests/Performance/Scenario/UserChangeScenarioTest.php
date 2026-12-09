<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;

final class UserChangeScenarioTest extends PerfTestCase
{
    private const string FIND_SINCE = 'UserChangeRepository::findSince';
    private const string FIND_LATEST_ID = 'UserChangeRepository::findLatestId';
    private const string DELETE_OLDER_THAN = 'UserChangeRepository::deleteOlderThan';

    protected function tearDown(): void
    {
        $this->entityManager->getConnection()->executeStatement('DELETE FROM user_change');

        parent::tearDown();
    }

    public function testReadingTheChangesOfOneReader(): void
    {
        $changes = $this->service(UserChanges::class);
        $userId = $this->mainUser()->requireId();
        $changes->recordEntryStates($userId, [new RecordedEntryStateModel(1, true, null)]);
        $changes->recordUnclassified($userId);

        $this->assertScenario(
            ScenarioKind::Request,
            static function () use ($changes, $userId): void {
                $changes->findSince($userId, $changes->findLatestId($userId) - 1);
            },
            new PlanPin(self::FIND_SINCE, 'user_change', 'idx_user_change_user'),
            new PlanPin(self::FIND_LATEST_ID, 'user_change', 'idx_user_change_user'),
        );
    }

    public function testPruningTheLog(): void
    {
        $changes = $this->service(UserChanges::class);
        $changes->recordUnclassified($this->mainUser()->requireId());

        $this->assertScenario(
            ScenarioKind::Background,
            static fn () => $changes->pruneOlderThan(new \DateTimeImmutable('-1 day')),
            new PlanPin(self::DELETE_OLDER_THAN, 'user_change', 'PRIMARY'),
        );
    }
}
