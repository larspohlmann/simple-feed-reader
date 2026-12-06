<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\EntryTranscript;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\TranscriptParagraph;
use App\Entity\User;
use App\Enum\TranscriptFormat;
use App\Repository\DatabasePlatform;
use App\Repository\EntryListRepository;
use App\Repository\EntrySearchQuery;
use App\Service\Library\Search\Model\SearchTermsModel;
use App\Tests\DbTestCase;
use App\Tests\Support\QueryRecorder;

/**
 * unreadMatchingEntryIdsForUser is the set SearchMarkReadService flips; it
 * must reject a read match and a too-new match on its own, not merely rely
 * on the service's downstream state check to hide the difference.
 */
final class UnreadMatchingEntryIdsForUserTest extends DbTestCase
{
    private User $user;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('ids@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);

        $this->feed = new Feed('https://example.com/feed.xml');
        $this->feed->setTitle('Example');
        $this->entityManager->persist($this->feed);

        $this->entityManager->persist(
            new Subscription($this->user, $this->feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );
        $this->entityManager->flush();
    }

    public function testOnlySqliteSelectsTheIdsDistinct(): void
    {
        /** @var QueryRecorder $recorder */
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        $recorder->reset();

        $this->repository()->unreadMatchingEntryIdsForUser(
            new EntrySearchQuery($this->user->requireId(), SearchTermsModel::fromInput('klima'), unread: true),
            new \DateTimeImmutable('2026-08-01T00:00:00Z'),
        );

        $isMySql = DatabasePlatform::isMySql($this->entityManager->getConnection());
        $selects = $recorder->queriesSelectingFrom('entry');
        self::assertCount(1, $selects);
        self::assertSame(!$isMySql, str_starts_with($selects[0], 'SELECT DISTINCT'));
    }

    private function repository(): EntryListRepository
    {
        $repository = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $repository);

        return $repository;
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

    /** @return list<int> */
    private function ids(string $input, string $until = '2100-01-01T00:00:00Z'): array
    {
        return $this->repository()->unreadMatchingEntryIdsForUser(
            new EntrySearchQuery($this->user->requireId(), SearchTermsModel::fromInput($input)),
            new \DateTimeImmutable($until),
        );
    }

    public function testReturnsTheIntegerIdOfAnUnreadMatch(): void
    {
        $entry = $this->entry('a', 'Klima report');

        self::assertSame([$entry->getId()], $this->ids('klima'));
    }

    public function testExcludesAMatchThatIsAlreadyRead(): void
    {
        $entry = $this->entry('b', 'Klima update');
        $state = new EntryState($this->user, $entry);
        $state->hide(new \DateTimeImmutable('2026-07-01 09:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        self::assertSame([], $this->ids('klima'));
    }

    public function testExcludesAMatchNewerThanUntil(): void
    {
        $this->entry('c', 'Klima forecast', '2026-08-01T00:00:00Z');

        self::assertSame([], $this->ids('klima', '2026-07-15T00:00:00Z'));
    }

    /**
     * The match sits in every searched column, carries the reader's own state row, and another reader follows the
     * same feed with a state row of their own: none of that may list the entry twice.
     */
    public function testListsAMatchOnceHoweverManyWaysItMatches(): void
    {
        $other = new User('other@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($other);
        $this->entityManager->persist(
            new Subscription($other, $this->feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );
        $everywhere = $this->entry('everywhere', 'Klima heute');
        $everywhere->recordText($everywhere->getText()->withSummary('Mehr zum Klima'));
        $transcript = new EntryTranscript($everywhere, 'https://example.com/t.vtt', TranscriptFormat::Vtt, null);
        $transcript->fill([new TranscriptParagraph(null, null, 'Klima, Klima')], 'Klima, Klima');
        $this->entityManager->persist($transcript);
        $this->entityManager->persist(new EntryState($this->user, $everywhere));
        $this->entityManager->persist(new EntryState($other, $everywhere));
        $plain = $this->entry('plain', 'Klima morgen');
        $this->entityManager->flush();

        $ids = $this->ids('klima');
        sort($ids);

        self::assertSame([$everywhere->requireId(), $plain->requireId()], $ids);
    }

    public function testExcludesANonMatch(): void
    {
        $this->entry('d', 'Cooking tips');

        self::assertSame([], $this->ids('klima'));
    }
}
