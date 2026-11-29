<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Repository\MutedTermCandidateRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;

final class MutedTermCandidateRepositoryTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private MutedTermCandidateRepository $candidates;

    protected function setUp(): void
    {
        parent::setUp();

        $this->candidates = new MutedTermCandidateRepository($this->entityManager);
    }

    public function testTheNewestEntryIdIsZeroWithoutEntries(): void
    {
        self::assertSame(0, $this->candidates->findNewestEntryId());
    }

    public function testTheNewestEntryIdIsTheHighestId(): void
    {
        $feed = $this->persistFeed('https://example.com/a.xml');
        $this->persistEntry($feed, 'older');
        $newest = $this->persistEntry($feed, 'newest');

        self::assertSame($newest->requireId(), $this->candidates->findNewestEntryId());
    }

    public function testMutingSubscribersAreKeyedByFeedAndLeaveOutSubscribersWithoutTerms(): void
    {
        $first = $this->persistFeed('https://example.com/a.xml');
        $second = $this->persistFeed('https://example.com/b.xml');
        $unasked = $this->persistFeed('https://example.com/c.xml');
        $alice = $this->subscribe($this->user('alice@example.com'), $first, $second, $unasked);
        $carol = $this->subscribe($this->user('carol@example.com'), $first);
        $this->subscribe($this->user('bob@example.com'), $first, $second);
        $this->persistMutedTerm($alice, MutedTermKind::Words, 'one');
        $this->persistMutedTerm($alice, MutedTermKind::Words, 'two');
        $this->persistMutedTerm($carol, MutedTermKind::Words, 'one');

        $subscriberIds = $this->candidates->findMutingSubscriberIdsByFeedIds(
            [$first->requireId(), $second->requireId()],
        );

        self::assertEqualsCanonicalizing(
            [$alice->requireId(), $carol->requireId()],
            $subscriberIds[$first->requireId()],
        );
        self::assertEqualsCanonicalizing([$first->requireId(), $second->requireId()], array_keys($subscriberIds));
        self::assertSame([$alice->requireId()], $subscriberIds[$second->requireId()]);
    }

    public function testNoFeedAsksNothing(): void
    {
        self::assertSame([], $this->candidates->findMutingSubscriberIdsByFeedIds([]));
    }

    private function subscribe(User $user, Feed ...$feeds): User
    {
        foreach ($feeds as $feed) {
            $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01')));
        }
        $this->entityManager->flush();

        return $user;
    }
}
