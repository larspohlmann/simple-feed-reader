<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Reading;

use App\Entity\EntryState;
use App\Enum\TrendingWindow;
use App\Repository\TrendingStoryListQuery;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Service\Library\Reading\TrendingStoryMarkReadService;
use App\Tests\DbTestCase;
use App\Tests\Support\LemmyPostCopies;
use App\Tests\Support\RequiresServices;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\TrendingFixtures;

final class TrendingStoryMarkReadServiceTest extends DbTestCase
{
    use RequiresServices;
    use SeedsUsers;

    public function testMarkingAStoryLeavesNoCopyOfAMemberUnread(): void
    {
        $reader = $this->user('story-copies@example.com');
        $copies = LemmyPostCopies::persistPair($this->entityManager, $reader);
        $story = new TrendingFixtures($this->entityManager, $reader)
            ->story(TrendingWindow::Day, '2026-11-14 09:00:00', $copies->localCopy);

        $this->requireService()->mark(
            new TrendingStoryListQuery($reader->requireId(), $story->requireId()),
            new \DateTimeImmutable('2026-11-15T00:00:00Z'),
        );

        $this->entityManager->clear();
        $copyState = $this->entityManager->getRepository(EntryState::class)
            ->findOneForUserEntry($reader->requireId(), $copies->allCopy->requireId());
        self::assertTrue($copyState?->isHidden());
    }

    public function testMarkingAStoryRecordsTheMembersAndTheirCopies(): void
    {
        $reader = $this->user('story-recorded@example.com');
        $copies = LemmyPostCopies::persistPair($this->entityManager, $reader);
        $story = new TrendingFixtures($this->entityManager, $reader)
            ->story(TrendingWindow::Day, '2026-11-14 09:00:00', $copies->localCopy);

        $this->requireService()->mark(
            new TrendingStoryListQuery($reader->requireId(), $story->requireId()),
            new \DateTimeImmutable('2026-11-15T00:00:00Z'),
        );

        $localId = $copies->localCopy->requireId();
        $allId = $copies->allCopy->requireId();
        self::assertEquals(
            [
                $localId => new RecordedEntryStateModel($localId, true, null),
                $allId => new RecordedEntryStateModel($allId, true, false),
            ],
            $this->requireFromContainer(UserChanges::class)->findSince($reader->requireId(), 0)->collectEntryStates(),
        );
    }

    private function requireService(): TrendingStoryMarkReadService
    {
        return $this->requireFromContainer(TrendingStoryMarkReadService::class);
    }
}
