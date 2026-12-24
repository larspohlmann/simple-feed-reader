<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\MutedTerm;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\MutedTermKind;
use App\Enum\VoteScore;
use App\Repository\MutedEntryDql;
use App\Repository\MutedEntrySql;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryShareFixtures;
use App\Tests\Support\LikedPostFixtures;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\StateMarks;

/** MutedEntryDql and its native twin MutedEntrySql read one fixture set the same way. */
final class MutedEntryPredicateParityTest extends DbTestCase
{
    use MutesEntries;

    private const string AT = '2026-11-29 12:00:00';

    private User $user;

    private User $other;

    private Feed $feed;

    private MutedTerm $term;

    /** @var array<string, int> entry id by fixture name */
    private array $entryIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = new User('muted-parity@example.com', new \DateTimeImmutable(self::AT));
        $this->other = new User('muted-parity-other@example.com', new \DateTimeImmutable(self::AT));
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->other);
        $this->feed = $this->persistFeed('https://muted-parity.example/feed.xml');
        $this->term = $this->persistMutedTerm($this->user, MutedTermKind::Words, 'election');

        $this->remember('unmuted', $this->persistEntry($this->feed, 'Election unmuted'));
        $this->remember('muted', $this->persistMutedEntry('Election muted'));
        $this->persistState($this->user, $this->persistMutedEntry('starred'), StateMarks::markFavorite(...));
        $this->persistState($this->user, $this->persistMutedEntry('kept'), StateMarks::markKept(...));
        $this->persistState(
            $this->user,
            $this->persistMutedEntry('local like'),
            static fn (EntryState $state): EntryState => StateMarks::markLiked(
                $state,
                new \DateTimeImmutable(self::AT),
            ),
        );
        $this->likeOnTheNetwork($this->persistMutedEntry('network like'));
        $this->vote($this->persistMutedEntry('Lemmy up-vote'), VoteScore::Up);
        $this->vote($this->persistMutedEntry('Lemmy down-vote'), VoteScore::Down);
        EntryShareFixtures::share(
            $this->entityManager,
            $this->user,
            $this->persistMutedEntry('shared'),
            new \DateTimeImmutable(self::AT),
        );
        $this->entityManager->flush();
        $this->label($this->user, $this->persistMutedEntry('labelled'));
        $othersPick = $this->persistMutedEntry('starred and labelled by another user');
        $this->persistState($this->other, $othersPick, StateMarks::markFavorite(...));
        $this->label($this->other, $othersPick);
    }

    public function testTheDqlAndTheNativeSqlShowTheSameEntries(): void
    {
        $visible = $this->collectIds(
            'unmuted',
            'starred',
            'kept',
            'local like',
            'network like',
            'Lemmy up-vote',
            'shared',
            'labelled',
        );

        self::assertSame($visible, $this->readDql(MutedEntryDql::buildNotMuted('e')));
        self::assertSame($visible, $this->readSql());
    }

    public function testTheMutedOnlyDqlShowsExactlyWhatTheTwinsHide(): void
    {
        $hidden = $this->collectIds('muted', 'Lemmy down-vote', 'starred and labelled by another user');

        self::assertSame($hidden, $this->readDql(MutedEntryDql::buildMutedOnly('e')));
    }

    /** @return list<int> */
    private function readDql(string $condition): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->entityManager->createQueryBuilder()
            ->select('e.id')
            ->from(Entry::class, 'e')
            ->where('e.feed = :feed')
            ->andWhere($condition)
            ->orderBy('e.id')
            ->setParameter('feed', $this->feed->requireId())
            ->setParameter('user', $this->user->requireId())
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /** @return list<int> */
    private function readSql(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT e.id FROM entry e WHERE e.feed_id = :feed AND ' . MutedEntrySql::buildNotMuted('e', ':user')
            . ' ORDER BY e.id',
            ['feed' => $this->feed->requireId(), 'user' => $this->user->requireId()],
        );

        return array_map(intval(...), $ids);
    }

    /** @return list<int> */
    private function collectIds(string ...$names): array
    {
        $ids = array_map(fn (string $name): int => $this->entryIds[$name], $names);
        sort($ids);

        return $ids;
    }

    private function remember(string $name, Entry $entry): void
    {
        $this->entryIds[$name] = $entry->requireId();
    }

    private function persistMutedEntry(string $name): Entry
    {
        $entry = $this->persistEntry($this->feed, 'Election ' . $name);
        $this->muteEntry($this->user, $entry, $this->term);
        $this->remember($name, $entry);

        return $entry;
    }

    /** @param \Closure(EntryState): EntryState $mark */
    private function persistState(User $user, Entry $entry, \Closure $mark): void
    {
        $this->entityManager->persist($mark(new EntryState($user, $entry)));
        $this->entityManager->flush();
    }

    private function label(User $owner, Entry $entry): void
    {
        $label = new Label($owner, 'label-' . $entry->requireId());
        $this->entityManager->persist($label);
        $this->entityManager->persist(new EntryLabel($label, $entry, new \DateTimeImmutable('2026-12-24T10:00:00Z')));
        $this->entityManager->flush();
    }

    private function likeOnTheNetwork(Entry $entry): void
    {
        $item = LikedPostFixtures::linkNewItem(
            $this->entityManager,
            $entry,
            CanonicalItemKind::Mastodon,
            'item-' . $entry->requireId(),
        );
        LikedPostFixtures::persistLike($this->entityManager, $this->user, $item, new \DateTimeImmutable(self::AT));
        $this->entityManager->flush();
    }

    private function vote(Entry $entry, VoteScore $score): void
    {
        $item = LikedPostFixtures::linkNewItem(
            $this->entityManager,
            $entry,
            CanonicalItemKind::Lemmy,
            'item-' . $entry->requireId(),
        );
        LikedPostFixtures::persistVote(
            $this->entityManager,
            $this->user,
            $item,
            $score,
            new \DateTimeImmutable(self::AT),
        );
        $this->entityManager->flush();
    }
}
