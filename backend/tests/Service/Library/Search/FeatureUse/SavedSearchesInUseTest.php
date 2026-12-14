<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search\FeatureUse;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\SavedSearch;
use App\Enum\PlannedTask;
use App\Repository\SavedSearchRepository;
use App\Service\Library\Search\FeatureUse\SavedSearchesInUse;
use App\Service\Library\Search\Membership\SettledCeiling;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;

final class SavedSearchesInUseTest extends DbTestCase
{
    use SeedsUsers;

    public function testNamesTheSavedSearchMembershipsTask(): void
    {
        self::assertSame([PlannedTask::SavedSearchMemberships], $this->check()->plannedTasks());
    }

    public function testSavedSearchesAreNotInUseWithoutASearch(): void
    {
        $this->settledEntry();

        self::assertFalse($this->check()->isInUse());
    }

    public function testSavedSearchesAreNotInUseWithoutAnEntryToMatch(): void
    {
        $this->search();

        self::assertFalse($this->check()->isInUse());
    }

    public function testSavedSearchesAreInUseForASearchBehindASettledEntry(): void
    {
        $this->settledEntry();
        $this->search();

        self::assertTrue($this->check()->isInUse());
    }

    public function testSavedSearchesAreNotInUseOnceEverySearchCaughtUp(): void
    {
        $entry = $this->settledEntry();
        $this->search()->advanceMatchedUpTo($entry->requireId());
        $this->entityManager->flush();

        self::assertFalse($this->check()->isInUse());
    }

    private function settledEntry(): Entry
    {
        $createdAt = new \DateTimeImmutable('-1 hour');
        $feed = new Feed('https://example.test/feed.xml');
        $entry = new Entry($feed, 'guid-1', null, 'Post', $createdAt, $createdAt);
        $this->entityManager->persist($feed);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function search(): SavedSearch
    {
        $search = new SavedSearch($this->user('saved-search@example.test'), 'climate', false);
        $this->entityManager->persist($search);
        $this->entityManager->flush();

        return $search;
    }

    private function check(): SavedSearchesInUse
    {
        $searches = self::getContainer()->get(SavedSearchRepository::class);
        $ceiling = self::getContainer()->get(SettledCeiling::class);
        self::assertInstanceOf(SavedSearchRepository::class, $searches);
        self::assertInstanceOf(SettledCeiling::class, $ceiling);

        return new SavedSearchesInUse($searches, $ceiling);
    }
}
