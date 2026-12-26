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

    private function persistShort(Feed $feed, string $title): Entry
    {
        $published = new \DateTimeImmutable('2026-11-29 10:00:00');
        $guid = uniqid('short-', true);
        $url = 'https://www.youtube.com/shorts/' . $guid;
        $short = new Entry($feed, $guid, $url, $title, $published, $published);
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
