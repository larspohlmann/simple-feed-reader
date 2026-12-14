<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Feed;

/** A feed no one subscribes to, which housekeeping reclaims. For a DbTestCase. */
trait SeedsOrphanedFeeds
{
    private function orphanedFeedId(): int
    {
        $orphan = new Feed('https://orphan.example.com/rss');
        $this->entityManager->persist($orphan);
        $this->entityManager->flush();

        return $orphan->requireId();
    }

    private function isFeedStored(int $feedId): bool
    {
        $this->entityManager->clear();

        return null !== $this->entityManager->getRepository(Feed::class)->find($feedId);
    }
}
