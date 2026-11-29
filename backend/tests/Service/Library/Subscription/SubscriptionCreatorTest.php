<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Subscription;

use App\Entity\MutedEntry;
use App\Enum\MutedTermKind;
use App\Service\Library\Subscription\SubscriptionCreator;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;

final class SubscriptionCreatorTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private function creator(): SubscriptionCreator
    {
        $creator = self::getContainer()->get(SubscriptionCreator::class);
        self::assertInstanceOf(SubscriptionCreator::class, $creator);

        return $creator;
    }

    public function testSubscribingToAFeedWithMatchingEntriesMutesThem(): void
    {
        $feed = $this->persistFeed();
        $matching = $this->persistEntry($feed, '(g+) x');
        $this->persistEntry($feed, 'Plain');
        $alice = $this->user('alice@example.com');
        $term = $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');

        $this->creator()->create($alice, $feed->getUrl(), 'xml', []);

        $rows = $this->entityManager->getRepository(MutedEntry::class)->findBy(['user' => $alice]);
        self::assertSame([$matching->requireId()], array_map(
            static fn (MutedEntry $row): int => $row->getEntry()->requireId(),
            $rows,
        ));
        self::assertSame($term->requireId(), $rows[0]->getMutedTerm()->requireId());
    }

    public function testSubscribingMutesTheEntriesWhoseWholeTitleIsATitleTerm(): void
    {
        $feed = $this->persistFeed();
        $matching = $this->persistEntry($feed, 'Weekly Roundup');
        $this->persistEntry($feed, 'Weekly Roundup #12');
        $alice = $this->user('alice@example.com');
        $this->persistMutedTerm($alice, MutedTermKind::Title, 'weekly roundup');

        $this->creator()->create($alice, $feed->getUrl(), 'xml', []);

        self::assertSame([$matching->requireId()], array_map(
            static fn (MutedEntry $row): int => $row->getEntry()->requireId(),
            $this->entityManager->getRepository(MutedEntry::class)->findBy(['user' => $alice]),
        ));
    }

    public function testSubscribingMutesNothingForAUserWithoutTerms(): void
    {
        $feed = $this->persistFeed();
        $this->persistEntry($feed, '(g+) x');

        $this->creator()->create($this->user('bob@example.com'), $feed->getUrl(), 'xml', []);

        self::assertSame([], $this->entityManager->getRepository(MutedEntry::class)->findAll());
    }

    public function testResubscribingMutesTheMatchingEntriesAgain(): void
    {
        $feed = $this->persistFeed();
        $matching = $this->persistEntry($feed, '(g+) x');
        $alice = $this->user('alice@example.com');
        $this->persistMutedTerm($alice, MutedTermKind::Words, '(g+)');
        $subscription = $this->creator()->create($alice, $feed->getUrl(), 'xml', []);
        $this->entityManager->remove($subscription);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement('DELETE FROM muted_entry');

        $this->creator()->create($alice, $feed->getUrl(), 'xml', []);

        $rows = $this->entityManager->getRepository(MutedEntry::class)->findAll();
        self::assertCount(1, $rows);
        self::assertSame($matching->requireId(), $rows[0]->getEntry()->requireId());
    }
}
