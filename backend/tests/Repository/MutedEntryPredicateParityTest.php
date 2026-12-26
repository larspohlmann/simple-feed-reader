<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\EntryTraits;
use App\Entity\Feed;
use App\Entity\Rule;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\RuleConditionKind;
use App\Enum\VoteScore;
use App\Repository\MutedEntryDql;
use App\Repository\MutedEntrySql;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryShareFixtures;
use App\Tests\Support\HidesShorts;
use App\Tests\Support\LikedPostFixtures;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\StateMarks;
use App\Tests\Support\StoredUserSettings;
use PHPUnit\Framework\Attributes\DataProvider;

/** MutedEntryDql and its native twin MutedEntrySql read one fixture set the same way. */
final class MutedEntryPredicateParityTest extends DbTestCase
{
    use HidesShorts;
    use MutesEntries;
    use NamesLabels;

    private const string AT = '2026-11-29 12:00:00';

    private const array EXEMPT = [
        'starred',
        'kept',
        'local like',
        'network like',
        'Lemmy up-vote',
        'shared',
        'labelled',
        'labelled by a rule and by hand',
    ];

    private const array NOT_EXEMPT = [
        'Lemmy down-vote',
        'labelled by a rule',
        'starred and labelled by another user',
    ];

    private User $user;

    private User $other;

    private Feed $feed;

    private Rule $rule;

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
        $this->rule = $this->persistRule($this->user, RuleConditionKind::Words, 'election');

        $this->remember('unmuted', $this->persistEntry($this->feed, 'Election unmuted'));
        $this->remember('muted', $this->persistMutedEntry('Election muted'));
        $this->persistPickedEntries($this->persistMutedEntry(...));
    }

    public function testTheDqlAndTheNativeSqlShowTheSameEntries(): void
    {
        $visible = $this->collectIds('unmuted', ...self::EXEMPT);

        self::assertSame($visible, $this->readDql(MutedEntryDql::buildNotMuted('e')));
        self::assertSame($visible, $this->readSql());
    }

    public function testTheMutedOnlyDqlShowsExactlyWhatTheTwinsHide(): void
    {
        $hidden = $this->collectIds('muted', ...self::NOT_EXEMPT);

        self::assertSame($hidden, $this->readDql(MutedEntryDql::buildMutedOnly('e')));

        $this->persistShort($this->feed, 'Short no rule mutes');
        $this->hideShorts($this->user);

        self::assertSame($hidden, $this->readDql(MutedEntryDql::buildMutedOnly('e')));
    }

    public function testTheTwinsLeaveOutTheShortsTheirReaderHidesAndDidNotPick(): void
    {
        $this->replaceEntriesWithShorts();
        $this->hideShorts($this->user);

        $visible = $this->collectIds(...self::EXEMPT);

        self::assertSame($visible, $this->readDql(MutedEntryDql::buildNotMuted('e')));
        self::assertSame($visible, $this->readSql());
    }

    public function testTheTwinsShowEveryShortToAReaderWhoHidesNone(): void
    {
        $this->replaceEntriesWithShorts();
        $this->hideShorts($this->other);

        $visible = $this->collectIds('plain', ...self::EXEMPT, ...self::NOT_EXEMPT);

        self::assertSame($visible, $this->readDql(MutedEntryDql::buildNotMuted('e')));
        self::assertSame($visible, $this->readSql());
    }

    public function testAMutedShortStaysMutedWhetherItsReaderHidesShortsOrNot(): void
    {
        $short = $this->persistShort($this->feed, 'Election short');
        $this->muteEntry($this->user, $short, $this->rule);

        $this->assertLeftOutAsMuted($short->requireId());
        $this->hideShorts($this->user);
        $this->assertLeftOutAsMuted($short->requireId());
    }

    /** @return iterable<string, array{int, list<string>}> */
    public static function provideHiddenTraits(): iterable
    {
        $withoutTheUnpickedOne = ['no trait', 'favorited'];
        $all = ['two traits', ...$withoutTheUnpickedOne];

        yield 'its first trait' => [2, $withoutTheUnpickedOne];
        yield 'its second trait' => [4, $withoutTheUnpickedOne];
        yield 'both its traits' => [6, $withoutTheUnpickedOne];
        yield 'one of its traits and another' => [12, $withoutTheUnpickedOne];
        yield 'every trait' => [2147483647, $withoutTheUnpickedOne];
        yield 'a lower trait it lacks' => [1, $all];
        yield 'a higher trait it lacks' => [8, $all];
        yield 'no trait' => [0, $all];
    }

    /** @param list<string> $visibleNames */
    #[DataProvider('provideHiddenTraits')]
    public function testTheTwinsLeaveOutAnEntryThatHasATraitItsReaderHides(int $hiddenBits, array $visibleNames): void
    {
        $this->feed = $this->persistFeed('https://traits-parity.example/feed.xml');
        $this->persistEntryWithTraits('two traits', 6);
        $this->persistEntryWithTraits('no trait', 0);
        $favorited = $this->persistEntryWithTraits('favorited', 6);
        $this->persistState($this->user, $favorited, StateMarks::markFavorite(...));
        StoredUserSettings::reading($this->entityManager, $this->user)->setHiddenTraits(new EntryTraits($hiddenBits));
        $this->entityManager->flush();

        $visible = $this->collectIds(...$visibleNames);

        self::assertSame($visible, $this->readDql(MutedEntryDql::buildNotMuted('e')), 'DQL');
        self::assertSame($visible, $this->readSql(), 'SQL');
        self::assertSame([], $this->readDql(MutedEntryDql::buildMutedOnly('e')));
    }

    public function testARuleLabelDoesNotExemptFromAMute(): void
    {
        $byRule = $this->entryIds['labelled by a rule'];
        $byRuleAndByHand = $this->entryIds['labelled by a rule and by hand'];

        foreach ([$this->readDql(MutedEntryDql::buildNotMuted('e')), $this->readSql()] as $visible) {
            self::assertNotContains($byRule, $visible);
            self::assertContains($byRuleAndByHand, $visible);
        }
    }

    private function assertLeftOutAsMuted(int $entryId): void
    {
        self::assertNotContains($entryId, $this->readDql(MutedEntryDql::buildNotMuted('e')));
        self::assertNotContains($entryId, $this->readSql());
        self::assertContains($entryId, $this->readDql(MutedEntryDql::buildMutedOnly('e')));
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

    /** @param \Closure(string): Entry $persistEntry stores and remembers the entry of that name */
    private function persistPickedEntries(\Closure $persistEntry): void
    {
        $this->persistState($this->user, $persistEntry('starred'), StateMarks::markFavorite(...));
        $this->persistState($this->user, $persistEntry('kept'), StateMarks::markKept(...));
        $this->persistState(
            $this->user,
            $persistEntry('local like'),
            static fn (EntryState $state): EntryState => StateMarks::markLiked(
                $state,
                new \DateTimeImmutable(self::AT),
            ),
        );
        $this->likeOnTheNetwork($persistEntry('network like'));
        $this->vote($persistEntry('Lemmy up-vote'), VoteScore::Up);
        $this->vote($persistEntry('Lemmy down-vote'), VoteScore::Down);
        EntryShareFixtures::share(
            $this->entityManager,
            $this->user,
            $persistEntry('shared'),
            new \DateTimeImmutable(self::AT),
        );
        $this->entityManager->flush();
        $this->label($this->user, $persistEntry('labelled'));
        $this->labelByRule($persistEntry('labelled by a rule'));
        $labelledTwice = $persistEntry('labelled by a rule and by hand');
        $this->labelByRule($labelledTwice);
        $this->label($this->user, $labelledTwice);
        $othersPick = $persistEntry('starred and labelled by another user');
        $this->persistState($this->other, $othersPick, StateMarks::markFavorite(...));
        $this->label($this->other, $othersPick);
    }

    private function persistMutedEntry(string $name): Entry
    {
        $entry = $this->persistEntry($this->feed, 'Election ' . $name);
        $this->muteEntry($this->user, $entry, $this->rule);
        $this->remember($name, $entry);

        return $entry;
    }

    private function persistEntryWithTraits(string $name, int $bits): Entry
    {
        $entry = $this->persistEntry($this->feed, $name);
        $entry->getLocation()->recordTraits(new EntryTraits($bits));
        $this->remember($name, $entry);

        return $entry;
    }

    /** The feed under test then holds Shorts that no rule mutes, one plain and one of each picked kind. */
    private function replaceEntriesWithShorts(): void
    {
        $this->feed = $this->persistFeed('https://shorts-parity.example/feed.xml');
        $persistNamedShort = function (string $name): Entry {
            $short = $this->persistShort($this->feed, $name);
            $this->remember($name, $short);

            return $short;
        };
        $persistNamedShort('plain');
        $this->persistPickedEntries($persistNamedShort);
    }

    private function label(User $owner, Entry $entry): void
    {
        $this->attachLabel($this->labelNamed($owner, 'label-' . $entry->requireId()), $entry);
    }

    private function labelByRule(Entry $entry): void
    {
        $this->attachLabelByRule($this->labelNamed($this->user, 'set by a rule'), $entry, $this->rule);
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
