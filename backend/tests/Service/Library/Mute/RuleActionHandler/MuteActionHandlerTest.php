<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute\RuleActionHandler;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\MutedEntry;
use App\Entity\Rule;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Repository\MutedEntryRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Mute\RuleActionHandler\MuteActionHandler;
use App\Service\Library\Rule\Model\RuleMatchModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;
use Symfony\Component\Clock\MockClock;

final class MuteActionHandlerTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private MuteActionHandler $handler;
    private User $alice;
    private User $bob;
    private Feed $feed;
    private Feed $otherFeed;

    protected function setUp(): void
    {
        parent::setUp();

        $mutedEntries = $this->entityManager->getRepository(MutedEntry::class);
        self::assertInstanceOf(MutedEntryRepository::class, $mutedEntries);
        $this->handler = new MuteActionHandler($mutedEntries, new NaiveUtcClock(new MockClock('2026-11-29 12:00:00')));
        $this->alice = $this->user('alice@example.com');
        $this->bob = $this->user('bob@example.com');
        $this->feed = $this->persistFeed('https://example.com/feed.xml');
        $this->otherFeed = $this->persistFeed('https://example.com/other.xml');
    }

    public function testApplyHidesEachMatchedPost(): void
    {
        $alicesRule = $this->persistRule($this->alice, RuleConditionKind::Words, 'tablet');
        $bobsRule = $this->persistRule($this->bob, RuleConditionKind::Words, 'phone');
        $tablet = $this->persistEntry($this->feed, 'A tablet');
        $phone = $this->persistEntry($this->feed, 'A phone');

        $stored = $this->handler->apply([self::match($alicesRule, $tablet), self::match($bobsRule, $phone)]);

        self::assertSame(2, $stored);
        self::assertSame(
            [self::row($alicesRule, $tablet), self::row($bobsRule, $phone)],
            $this->findRows(),
        );
        $row = $this->entityManager->getRepository(MutedEntry::class)->findOneBy(['entry' => $tablet->requireId()]);
        self::assertSame('2026-11-29 12:00:00', $row?->getMutedAt()->format('Y-m-d H:i:s'));
    }

    public function testApplyKeepsTheRuleThatHidThePostFirst(): void
    {
        $first = $this->persistRule($this->alice, RuleConditionKind::Words, 'tablet');
        $second = $this->persistRule($this->alice, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->handler->apply([self::match($first, $entry)]);

        self::assertSame(0, $this->handler->apply([self::match($second, $entry)]));

        self::assertSame([self::row($first, $entry)], $this->findRows());
    }

    public function testWithdrawTakesBackEverythingWithoutKeptFeeds(): void
    {
        $rule = $this->persistRule($this->alice, RuleConditionKind::Words, 'tablet');
        $otherRule = $this->persistRule($this->alice, RuleConditionKind::Words, 'phone');
        $older = $this->persistEntry($this->feed, 'A tablet');
        $newer = $this->persistEntry($this->otherFeed, 'Another tablet');
        $phone = $this->persistEntry($this->feed, 'A phone');
        $this->muteEntry($this->alice, $newer, $rule);
        $this->muteEntry($this->alice, $older, $rule);
        $this->muteEntry($this->alice, $phone, $otherRule);

        $withdrawnIds = $this->handler->withdraw($rule->requireId(), []);

        self::assertSame([$older->requireId(), $newer->requireId()], $withdrawnIds);
        self::assertSame([self::row($otherRule, $phone)], $this->findRows());
    }

    public function testWithdrawKeepsPostsInTheKeptFeeds(): void
    {
        $rule = $this->persistRule($this->alice, RuleConditionKind::Words, 'tablet');
        $kept = $this->persistEntry($this->feed, 'A tablet');
        $dropped = $this->persistEntry($this->otherFeed, 'Another tablet');
        $this->muteEntry($this->alice, $kept, $rule);
        $this->muteEntry($this->alice, $dropped, $rule);

        $withdrawnIds = $this->handler->withdraw($rule->requireId(), [$this->feed->requireId()]);

        self::assertSame([$dropped->requireId()], $withdrawnIds);
        self::assertSame([self::row($rule, $kept)], $this->findRows());
    }

    public function testForgetEntriesDropsRowsOfEveryUser(): void
    {
        $alicesRule = $this->persistRule($this->alice, RuleConditionKind::Words, 'tablet');
        $bobsRule = $this->persistRule($this->bob, RuleConditionKind::Words, 'tablet');
        $forgotten = $this->persistEntry($this->feed, 'A tablet');
        $kept = $this->persistEntry($this->feed, 'Another tablet');
        $this->muteEntry($this->alice, $forgotten, $alicesRule);
        $this->muteEntry($this->bob, $forgotten, $bobsRule);
        $this->muteEntry($this->alice, $kept, $alicesRule);

        $this->handler->forgetEntries([$forgotten->requireId()]);

        self::assertSame([self::row($alicesRule, $kept)], $this->findRows());
    }

    public function testForgetFeedsDropsOnlyThatUsersRows(): void
    {
        $alicesRule = $this->persistRule($this->alice, RuleConditionKind::Words, 'tablet');
        $bobsRule = $this->persistRule($this->bob, RuleConditionKind::Words, 'tablet');
        $inFeed = $this->persistEntry($this->feed, 'A tablet');
        $elsewhere = $this->persistEntry($this->otherFeed, 'Another tablet');
        $this->muteEntry($this->alice, $inFeed, $alicesRule);
        $this->muteEntry($this->alice, $elsewhere, $alicesRule);
        $this->muteEntry($this->bob, $inFeed, $bobsRule);

        $this->handler->forgetFeeds($this->alice->requireId(), [$this->feed->requireId()]);

        self::assertSame(
            [self::row($alicesRule, $elsewhere), self::row($bobsRule, $inFeed)],
            $this->findRows(),
        );
    }

    private static function match(Rule $rule, Entry $entry): RuleMatchModel
    {
        return new RuleMatchModel(RuleModel::fromRule($rule, null), $entry->requireId());
    }

    /** @return array{int, int, int} */
    private static function row(Rule $rule, Entry $entry): array
    {
        return [$rule->getUser()->requireId(), $entry->requireId(), $rule->requireId()];
    }

    /** @return list<array{int, int, int}> user, entry and rule of every muted_entry row */
    private function findRows(): array
    {
        $this->entityManager->clear();

        return array_map(
            static fn (MutedEntry $row): array => self::row($row->getRule(), $row->getEntry()),
            $this->entityManager->getRepository(MutedEntry::class)->findBy([], ['user' => 'ASC', 'entry' => 'ASC']),
        );
    }
}
