<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryText;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Repository\YourStreamSourceRepository;
use App\Service\Curation\YourStream\Model\StreamCandidateModel;
use App\Service\Curation\YourStream\Model\StreamEntryModel;
use App\Tests\DbTestCase;
use App\Tests\Support\HoldsEntriesInSavedSearches;

final class YourStreamSourceRepositoryTest extends DbTestCase
{
    use HoldsEntriesInSavedSearches;

    private YourStreamSourceRepository $sources;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->feed = new Feed('https://example.com/source.xml');
        $this->entityManager->persist($this->feed);
        $sources = self::getContainer()->get(YourStreamSourceRepository::class);
        self::assertInstanceOf(YourStreamSourceRepository::class, $sources);
        $this->sources = $sources;
    }

    public function testTheIdBeforeTheFirstEntrySinceIsJustBelowTheLowestIdAtOrAfterTheInstant(): void
    {
        $this->entry('old', '2026-10-01 00:00:00');
        $boundary = $this->entry('boundary', '2026-10-28 00:00:00');
        $this->entry('recent', '2026-11-20 00:00:00');
        $lateOldDate = $this->entry('older-id-later', '2026-10-15 00:00:00');
        $this->entityManager->flush();

        $before = $this->sources->findIdBeforeFirstEntrySince(new \DateTimeImmutable('2026-10-28 00:00:00'));

        self::assertSame($boundary->requireId() - 1, $before);
        self::assertLessThan($lateOldDate->requireId(), $before);
    }

    public function testNoEntryAtOrAfterTheInstantIsNull(): void
    {
        $this->entry('old', '2026-10-01 00:00:00');
        $this->entityManager->flush();

        self::assertNull($this->sources->findIdBeforeFirstEntrySince(new \DateTimeImmutable('2026-11-01 00:00:00')));
    }

    public function testEntriesComeInTheAskedOrderAndSkipMissingIds(): void
    {
        $first = $this->entry('first', '2026-10-01 00:00:00');
        $second = $this->entry('second', '2026-10-02 00:00:00');
        $this->entityManager->flush();

        $entries = $this->sources->findEntries([$second->requireId(), 999999, $first->requireId()]);

        self::assertSame(
            [$second->requireId(), $first->requireId()],
            array_map(static fn (StreamEntryModel $entry): int => $entry->id, $entries),
        );
        self::assertSame([], $this->sources->findEntries([]));
    }

    public function testAnEntryWithoutALanguageTakesItsFeedsAndTheEntrysOwnWins(): void
    {
        $this->feed->recordTraits($this->feed->getTraits()->withLanguage(FeedLanguage::German));
        $plain = $this->entry('plain', '2026-10-01 00:00:00');
        $plain->recordText(new EntryText('Kurz', '<p>Kurz und lang</p>', null));
        $french = $this->entry('french', '2026-10-01 00:00:00');
        $french->recordText(new EntryText('Bref', null, FeedLanguage::French));
        $this->entityManager->flush();

        self::assertEquals(
            [
                new StreamEntryModel($plain->requireId(), FeedLanguage::German, 'plain', 'Kurz'),
                new StreamEntryModel($french->requireId(), FeedLanguage::French, 'french', 'Bref'),
            ],
            $this->sources->findEntries([$plain->requireId(), $french->requireId()]),
        );
    }

    public function testTheSummaryIsCutTo2000CharactersAndAMissingOneStaysMissing(): void
    {
        $long = $this->entry('long', '2026-10-01 00:00:00');
        $long->recordText(new EntryText(str_repeat('ä', 2001), null, null));
        $none = $this->entry('none', '2026-10-01 00:00:00');
        $this->entityManager->flush();

        [$cut, $missing] = $this->sources->findEntries([$long->requireId(), $none->requireId()]);

        self::assertSame(str_repeat('ä', 2000), $cut->summary);
        self::assertNull($missing->summary);
    }

    public function testAnAccountWhoseSavedSearchHoldsTheEntryIsNotACandidateForIt(): void
    {
        [$first, $second] = $this->subscribers();
        $held = $this->entry('held', '2026-10-01 00:00:00');
        $this->holdInSavedSearch($first, $held);

        $candidates = $this->sources->findCandidates(
            [$first->requireId(), $second->requireId()],
            [$held->requireId()],
            new \DateTimeImmutable('2026-09-01 00:00:00'),
        );

        self::assertSame([[$held->requireId(), [$second->requireId()]]], $this->summarize($candidates));
    }

    public function testAnEntryHeldForEveryAccountCarryingItIsNoCandidate(): void
    {
        [$first, $second] = $this->subscribers();
        $held = $this->entry('held', '2026-10-01 00:00:00');
        $this->holdInSavedSearch($first, $held);
        $this->holdInSavedSearch($second, $held);

        $candidates = $this->sources->findCandidates(
            [$first->requireId(), $second->requireId()],
            [$held->requireId()],
            new \DateTimeImmutable('2026-09-01 00:00:00'),
        );

        self::assertSame([], $candidates);
    }

    public function testAnotherEntryOfTheSameAccountStaysACandidate(): void
    {
        [$first, $second] = $this->subscribers();
        $held = $this->entry('held', '2026-10-01 00:00:00');
        $free = $this->entry('free', '2026-10-01 00:00:00');
        $this->holdInSavedSearch($first, $held);

        $candidates = $this->sources->findCandidates(
            [$first->requireId(), $second->requireId()],
            [$held->requireId(), $free->requireId()],
            new \DateTimeImmutable('2026-09-01 00:00:00'),
        );

        self::assertSame(
            [
                [$held->requireId(), [$second->requireId()]],
                [$free->requireId(), [$first->requireId(), $second->requireId()]],
            ],
            $this->summarize($candidates),
        );
    }

    public function testEveryHeldEntryOfTheChunkLosesItsHolder(): void
    {
        [$first, $second] = $this->subscribers();
        $heldByFirst = $this->entry('held-by-first', '2026-10-01 00:00:00');
        $heldBySecond = $this->entry('held-by-second', '2026-10-01 00:00:00');
        $this->holdInSavedSearch($first, $heldByFirst);
        $this->holdInSavedSearch($second, $heldBySecond);

        $candidates = $this->sources->findCandidates(
            [$first->requireId(), $second->requireId()],
            [$heldByFirst->requireId(), $heldBySecond->requireId()],
            new \DateTimeImmutable('2026-09-01 00:00:00'),
        );

        self::assertSame(
            [
                [$heldByFirst->requireId(), [$second->requireId()]],
                [$heldBySecond->requireId(), [$first->requireId()]],
            ],
            $this->summarize($candidates),
        );
    }

    private function entry(string $guid, string $effectiveAt): Entry
    {
        $date = new \DateTimeImmutable($effectiveAt);
        $entry = new Entry($this->feed, $guid, null, $guid, $date, $date);
        $this->entityManager->persist($entry);

        return $entry;
    }

    /** @return array{User, User} */
    private function subscribers(): array
    {
        $users = [];
        foreach (['first@example.com', 'second@example.com'] as $email) {
            $user = new User($email, new \DateTimeImmutable('2026-07-01T00:00:00Z'));
            $this->entityManager->persist($user);
            $this->entityManager->persist(
                new Subscription($user, $this->feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
            );
            $users[] = $user;
        }
        $this->entityManager->flush();

        return [$users[0], $users[1]];
    }

    /**
     * @param list<StreamCandidateModel> $candidates
     *
     * @return list<array{int, list<int>}>
     */
    private function summarize(array $candidates): array
    {
        return array_map(
            static fn (StreamCandidateModel $candidate): array => [$candidate->entry->id, $candidate->userIds],
            $candidates,
        );
    }
}
