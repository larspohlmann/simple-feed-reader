<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Reading;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Service\Library\Reading\SearchMarkReadService;
use App\Tests\DbTestCase;
use App\Tests\Support\LemmyPostCopies;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\RequiresServices;

final class SearchMarkReadServiceTest extends DbTestCase
{
    use RequiresServices;

    private User $user;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('searcher@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);

        $this->feed = new Feed('https://example.com/feed.xml');
        $this->feed->setTitle('Example');
        $this->entityManager->persist($this->feed);

        $this->entityManager->persist(
            new Subscription($this->user, $this->feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );
        $this->entityManager->flush();
    }

    private function entry(
        string $guid,
        string $title,
        string $effectiveDate = '2026-07-10T00:00:00Z',
    ): Entry {
        $entry = new Entry(
            $this->feed,
            $guid,
            'https://example.com/' . $guid,
            $title,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable($effectiveDate),
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function unreadStateFor(Entry $entry): EntryState
    {
        return $this->persisted(new EntryState($this->user, $entry));
    }

    private function readStateFor(Entry $entry): EntryState
    {
        $state = new EntryState($this->user, $entry);
        $state->hide(new \DateTimeImmutable('2026-07-05T00:00:00Z'));

        return $this->persisted($state);
    }

    private function persisted(EntryState $state): EntryState
    {
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        return $state;
    }

    private function stateOf(Entry $entry): ?EntryState
    {
        // Bulk DQL writes bypass the identity map: clear it first so this read
        // does not serve a stale pre-mark instance (the project's "bulk DQL
        // fools tests" gotcha).
        $this->entityManager->clear();

        return $this->entityManager->getRepository(EntryState::class)
            ->findOneBy(['user' => $this->user->getId(), 'entry' => $entry->getId()]);
    }

    public function testCreatesAStateRowForAMatchWithNoExistingState(): void
    {
        $entry = $this->entry('a', 'Klima report');

        $this->requireService()->mark($this->user, 'klima', new \DateTimeImmutable('2100-01-01'));

        $state = $this->stateOf($entry);
        self::assertNotNull($state);
        self::assertTrue($state->isHidden());
    }

    public function testFlipsAnExplicitlyUnreadMatch(): void
    {
        $entry = $this->entry('b', 'Klima update');
        $this->unreadStateFor($entry);

        $this->requireService()->mark($this->user, 'klima', new \DateTimeImmutable('2100-01-01'));

        $state = $this->stateOf($entry);
        self::assertNotNull($state);
        self::assertTrue($state->isHidden());
    }

    public function testAFlippedMatchIsStampedWithTheMarkingInstant(): void
    {
        $entry = $this->entry('stamp', 'Klima stamp');
        $this->unreadStateFor($entry);
        $before = (new \DateTimeImmutable())->modify('-1 second');

        $this->requireService()->mark($this->user, 'klima', new \DateTimeImmutable('2100-01-01'));

        $after = (new \DateTimeImmutable())->modify('+1 second');
        $hiddenAt = $this->stateOf($entry)?->getHiddenAt();
        self::assertNotNull($hiddenAt);
        self::assertGreaterThanOrEqual($before, $hiddenAt);
        self::assertLessThanOrEqual($after, $hiddenAt);
    }

    public function testLeavesAnAlreadyReadMatchUnchanged(): void
    {
        $entry = $this->entry('c', 'Klima old');
        $existing = $this->readStateFor($entry);
        $hiddenAt = $existing->getHiddenAt();

        $this->requireService()->mark($this->user, 'klima', new \DateTimeImmutable('2100-01-01'));

        $state = $this->stateOf($entry);
        self::assertNotNull($state);
        self::assertTrue($state->isHidden());
        self::assertEquals($hiddenAt, $state->getHiddenAt());
    }

    public function testLeavesANonMatchUnread(): void
    {
        $entry = $this->entry('d', 'Cooking tips');

        $this->requireService()->mark($this->user, 'klima', new \DateTimeImmutable('2100-01-01'));

        self::assertNull($this->stateOf($entry));
    }

    public function testWholeWordQueryMarksOnlyWholeWordMatches(): void
    {
        $whole = $this->entry('e', 'A punk revival');
        $substring = $this->entry('f', 'Steampunk gadgets');

        $this->requireService()->mark($this->user, 'punk ', new \DateTimeImmutable('2100-01-01'));

        $wholeState = $this->stateOf($whole);
        self::assertNotNull($wholeState);
        self::assertTrue($wholeState->isHidden());
        self::assertNull($this->stateOf($substring));
    }

    public function testAMatchNewerThanUntilStaysUnread(): void
    {
        $entry = $this->entry('g', 'Klima forecast', '2026-08-01T00:00:00Z');

        $this->requireService()->mark($this->user, 'klima', new \DateTimeImmutable('2026-07-15T00:00:00Z'));

        self::assertNull($this->stateOf($entry));
    }

    public function testMarkingAMatchLeavesNoCopyUnread(): void
    {
        $subscriptions = new NetworkFeedSubscriptions($this->entityManager);
        $local = $subscriptions->subscribe($this->user, LemmyPostCopies::LOCAL_FEED);
        $all = $subscriptions->subscribe($this->user, LemmyPostCopies::ALL_FEED);
        LemmyPostCopies::persistCopy($this->entityManager, $local->getFeed(), 'local-copy');
        $lateCopy = LemmyPostCopies::persistCopy(
            $this->entityManager,
            $all->getFeed(),
            'all-copy',
            '2026-11-20T00:00:00Z',
        );

        $this->requireService()->mark($this->user, 'post', new \DateTimeImmutable('2026-11-15T00:00:00Z'));

        self::assertTrue($this->stateOf($lateCopy)?->isHidden());
    }

    public function testMarkingTheSearchRecordsTheMarkedEntries(): void
    {
        $first = $this->entry('rec-a', 'Klima recorded one');
        $second = $this->entry('rec-b', 'Klima recorded two');
        $this->entry('rec-c', 'Cooking tips');

        $this->requireService()->mark($this->user, 'klima', new \DateTimeImmutable('2100-01-01'));

        $firstId = $first->requireId();
        $secondId = $second->requireId();
        self::assertEquals(
            [
                $firstId => new RecordedEntryStateModel($firstId, true, null),
                $secondId => new RecordedEntryStateModel($secondId, true, null),
            ],
            $this->requireFromContainer(UserChanges::class)
                ->findSince($this->user->requireId(), 0)
                ->collectEntryStates(),
        );
    }

    private function requireService(): SearchMarkReadService
    {
        return $this->requireFromContainer(SearchMarkReadService::class);
    }
}
