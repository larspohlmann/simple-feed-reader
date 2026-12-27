<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Category;
use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryCategory;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\MutedEntry;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\Support\RuleText;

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

    /** @return list<Entry> lowest id first, taking the feeds in turn, stored in one flush */
    private function persistEntriesInTurn(int $count, string $title, Feed ...$feeds): array
    {
        $published = new \DateTimeImmutable('2026-11-29 09:00:00');
        $entries = [];
        for ($index = 0; $index < $count; ++$index) {
            $feed = $feeds[$index % \count($feeds)];
            $entry = new Entry($feed, uniqid('guid-', true), null, $title, $published, $published);
            $this->entityManager->persist($entry);
            $entries[] = $entry;
        }
        $this->entityManager->flush();

        return $entries;
    }

    /** @param (\Closure(EntryState): EntryState)|null $mark without one the entry is unread and has no mark */
    private function persistState(User $user, Entry $entry, ?\Closure $mark = null): void
    {
        $state = new EntryState($user, $entry);
        $this->entityManager->persist($mark === null ? $state : $mark($state));
        $this->entityManager->flush();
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

    private function persistRule(User $user, RuleConditionKind $kind, string $term): Rule
    {
        $rule = new Rule(
            $user,
            RuleAction::Mute,
            $kind,
            $term,
            RuleText::requireNormalized($kind, $term),
            new \DateTimeImmutable('2026-11-29 12:00:00'),
        );
        $this->entityManager->persist($rule);
        $this->entityManager->flush();

        return $rule;
    }

    /** Links the user's subscriptions to these feeds; no feed makes a rule with no feed left. */
    private function persistRestrictedRule(User $user, RuleConditionKind $kind, string $rule, Feed ...$feeds): Rule
    {
        $subscriptions = [];
        foreach ($feeds as $feed) {
            $subscriptions[] = $this->entityManager->getRepository(Subscription::class)
                ->findOneBy(['user' => $user, 'feed' => $feed])
                ?? throw new \LogicException(\sprintf('The user does not follow %s.', $feed->getUrl()));
        }
        $rule = $this->persistRule($user, $kind, $rule);
        $rule->restrictToSubscriptions($subscriptions);
        $this->entityManager->flush();

        return $rule;
    }

    private function muteEntry(User $user, Entry $entry, Rule $rule): void
    {
        $mutedAt = new \DateTimeImmutable('2026-11-29 12:00:00');
        $this->entityManager->persist(new MutedEntry($user, $entry, $rule, $mutedAt));
        $this->entityManager->flush();
    }

    /** @return list<array{int, int, int}> user, entry and rule of every muted_entry row */
    private function findMutedRows(): array
    {
        $this->entityManager->clear();

        return array_map(
            static fn (MutedEntry $row): array => [
                $row->getUser()->requireId(),
                $row->getEntry()->requireId(),
                $row->getRule()->requireId(),
            ],
            $this->entityManager->getRepository(MutedEntry::class)->findBy([], ['user' => 'ASC', 'entry' => 'ASC']),
        );
    }
}
