<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\RecommendationCandidateRepository;
use App\Repository\TitledEntry;
use App\Tests\DbTestCase;

/** An entry one of the reader's saved searches holds is not a For you candidate (#2819). */
final class SavedSearchForYouPoolTest extends DbTestCase
{
    private User $reader;
    private User $other;
    private Feed $feed;
    /** @var array<int, SavedSearch> */
    private array $searches = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->reader = $this->user('reader@example.com');
        $this->other = $this->user('other@example.com');
        $this->feed = $this->subscribedFeed('https://one.example.com/feed.xml');
    }

    public function testAnEntryTheReadersSavedSearchHoldsIsNotInThePool(): void
    {
        $held = $this->entry($this->feed, 'held', '2026-08-02T00:00:00Z');
        $free = $this->entry($this->feed, 'free', '2026-08-01T00:00:00Z');
        $this->hold($this->reader, $held);

        self::assertSame([$free->requireId()], $this->poolIds());
    }

    public function testAnEntryOnlyAnotherUsersSavedSearchHoldsStaysInThePool(): void
    {
        $held = $this->entry($this->feed, 'held', '2026-08-02T00:00:00Z');
        $free = $this->entry($this->feed, 'free', '2026-08-01T00:00:00Z');
        $this->hold($this->other, $held);

        self::assertSame([$held->requireId(), $free->requireId()], $this->poolIds());
    }

    public function testAHeldLowestIdCopyDoesNotHideItsUnheldDuplicateFromThePool(): void
    {
        $lowerIdCopy = $this->entry($this->feed, 'original', '2026-08-01T00:00:00Z', 'same');
        $higherIdCopy = $this->entry(
            $this->subscribedFeed('https://two.example.com/feed.xml'),
            'copy',
            '2026-08-01T00:00:00Z',
            'same',
        );
        $this->hold($this->reader, $lowerIdCopy);

        self::assertSame([$higherIdCopy->requireId()], $this->poolIds());
    }

    public function testAResumedSnapshotKeepsAnEntryHeldAfterItWasTaken(): void
    {
        $held = $this->entry($this->feed, 'held', '2026-08-01T00:00:00Z');
        $this->hold($this->reader, $held);

        $ids = array_map(
            static fn (TitledEntry $titled): int => $titled->entry->requireId(),
            $this->candidates()->forIds($this->reader->requireId(), [$held->requireId()]),
        );

        self::assertSame([$held->requireId()], $ids);
    }

    private function user(string $email): User
    {
        $user = new User($email, new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function subscribedFeed(string $url): Feed
    {
        $feed = new Feed($url);
        $this->entityManager->persist($feed);
        $this->entityManager->persist(
            new Subscription($this->reader, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );
        $this->entityManager->flush();

        return $feed;
    }

    private function entry(Feed $feed, string $guid, string $date, ?string $urlHash = null): Entry
    {
        $dated = new \DateTimeImmutable($date);
        $entry = new Entry($feed, $guid, 'https://example.com/' . $guid, 'Title ' . $guid, $dated, $dated, $urlHash);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function hold(User $user, Entry $entry): void
    {
        $userId = $user->requireId();
        $this->searches[$userId] ??= new SavedSearch($user, 'term', false);
        $this->entityManager->persist($this->searches[$userId]);
        $this->entityManager->persist(
            new SavedSearchEntry($this->searches[$userId], $entry, new \DateTimeImmutable('2026-12-10 09:00:00')),
        );
        $this->entityManager->flush();
    }

    /** @return list<int> */
    private function poolIds(): array
    {
        $pool = $this->candidates()->newestPool(
            $this->reader->requireId(),
            new \DateTimeImmutable('2026-01-01T00:00:00Z'),
            50,
        );

        return array_map(static fn (TitledEntry $titled): int => $titled->entry->requireId(), $pool);
    }

    private function candidates(): RecommendationCandidateRepository
    {
        $repository = self::getContainer()->get(RecommendationCandidateRepository::class);
        self::assertInstanceOf(RecommendationCandidateRepository::class, $repository);

        return $repository;
    }
}
