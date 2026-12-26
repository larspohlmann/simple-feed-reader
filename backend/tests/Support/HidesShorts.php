<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\User;

/** Shorts, and the preference that leaves them out. For a test case with an $entityManager. */
trait HidesShorts
{
    private function hideShorts(User $user): void
    {
        $this->storeHidingShorts($user, true);
    }

    private function showShorts(User $user): void
    {
        $this->storeHidingShorts($user, false);
    }

    /** Two Shorts with one $videoId, in different feeds, are copies of each other. */
    private function persistShort(Feed $feed, string $title, ?string $videoId = null): Entry
    {
        $published = new \DateTimeImmutable('2026-11-29 10:00:00');
        $videoId ??= uniqid('short-', true);
        $url = 'https://www.youtube.com/shorts/' . $videoId;
        $short = new Entry($feed, $videoId, $url, $title, $published, $published, hash('sha256', $url));
        $short->getLocation()->markShort();
        $this->entityManager->persist($short);
        $this->entityManager->flush();

        return $short;
    }

    private function storeHidingShorts(User $user, bool $hiding): void
    {
        StoredUserSettings::reading($this->entityManager, $user)->setHidingShorts($hiding);
        $this->entityManager->flush();
    }
}
