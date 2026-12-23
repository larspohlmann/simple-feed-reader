<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Category;
use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryCategory;
use App\Entity\Feed;
use App\Entity\MutedEntry;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Support\MutedTermText;

trait MutesEntries
{
    /** FeedNetworkListener classifies a feed by its address as it is persisted. */
    private function persistFeed(string $url = NetworkFeedSubscriptions::PLAIN): Feed
    {
        $feed = new Feed($url);
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed;
    }

    private function subscribe(User $user, Feed $feed): Subscription
    {
        $subscription = new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01 00:00:00'));
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        return $subscription;
    }

    private function persistEntry(Feed $feed, string $title, ?string $authorUrl = null): Entry
    {
        $published = new \DateTimeImmutable('2026-11-29 10:00:00');
        $entry = new Entry($feed, uniqid('guid-', true), null, $title, $published, $published);
        $entry->setAuthor(new EntryAuthor(null, $authorUrl));
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function persistCategories(Entry $entry, string ...$labels): void
    {
        foreach (array_values($labels) as $position => $label) {
            $key = mb_strtolower($label);
            $category = $this->entityManager->getRepository(Category::class)->findOneBy(['canonicalKey' => $key])
                ?? new Category($key, '');
            $this->entityManager->persist($category);
            $this->entityManager->flush();
            $this->entityManager->persist(new EntryCategory($entry, $category, $position, $label));
        }
        $this->entityManager->flush();
    }

    private function persistMutedTerm(User $user, MutedTermKind $kind, string $term): MutedTerm
    {
        $mutedTerm = new MutedTerm(
            $user,
            $kind,
            $term,
            MutedTermText::requireNormalized($kind, $term),
            new \DateTimeImmutable('2026-11-29 12:00:00'),
        );
        $this->entityManager->persist($mutedTerm);
        $this->entityManager->flush();

        return $mutedTerm;
    }

    /** Links the user's subscriptions to these feeds; no feed makes a term with no feed left. */
    private function persistRestrictedTerm(User $user, MutedTermKind $kind, string $term, Feed ...$feeds): MutedTerm
    {
        $subscriptions = [];
        foreach ($feeds as $feed) {
            $subscriptions[] = $this->entityManager->getRepository(Subscription::class)
                ->findOneBy(['user' => $user, 'feed' => $feed])
                ?? throw new \LogicException(\sprintf('The user does not follow %s.', $feed->getUrl()));
        }
        $mutedTerm = $this->persistMutedTerm($user, $kind, $term);
        $mutedTerm->restrictToSubscriptions($subscriptions);
        $this->entityManager->flush();

        return $mutedTerm;
    }

    private function muteEntry(User $user, Entry $entry, MutedTerm $term): void
    {
        $mutedAt = new \DateTimeImmutable('2026-11-29 12:00:00');
        $this->entityManager->persist(new MutedEntry($user, $entry, $term, $mutedAt));
        $this->entityManager->flush();
    }
}
