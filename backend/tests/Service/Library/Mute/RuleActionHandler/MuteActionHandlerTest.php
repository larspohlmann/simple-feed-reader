<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute\RuleActionHandler;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\MutedEntry;
use App\Entity\Rule;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Repository\MutedEntryRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Mute\RuleActionHandler\MuteActionHandler;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Model\RuleMatchModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Tests\DbTestCase;
use App\Tests\Support\ChangesRulesMeanwhile;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;

final class MuteActionHandlerTest extends DbTestCase
{
    use ChangesRulesMeanwhile;
    use MutesEntries;
    use NamesLabels;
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
            $this->findMutedRows(),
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

        self::assertSame([self::row($first, $entry)], $this->findMutedRows());
    }

    public function testApplyKeepsTheFirstOfTwoRulesThatMatchThePostTogether(): void
    {
        $first = $this->persistRule($this->alice, RuleConditionKind::Words, 'tablet');
        $second = $this->persistRule($this->alice, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');

        self::assertSame(1, $this->handler->apply([self::match($first, $entry), self::match($second, $entry)]));

        self::assertSame([self::row($first, $entry)], $this->findMutedRows());
    }

    #[DataProvider('changesOfTheDefinition')]
    public function testAMatchOfADefinitionThatChangedMeanwhileIsNotStored(
        RuleConditionModel $condition,
        RuleAction $action,
    ): void {
        $this->subscribe($this->alice, $this->feed);
        $label = $this->labelNamed($this->alice, 'Work');
        $rule = $this->persistRule($this->alice, RuleConditionKind::Words, 'tablet');
        $entry = $this->persistEntry($this->feed, 'A tablet');
        $labelId = RuleAction::Label === $action ? $label->requireId() : null;

        $this->matchWhileTheRuleChanges(
            $entry,
            $rule,
            new RuleDefinitionModel($condition, $action, $labelId),
            'INTO muted_entry',
        );
        self::assertSame([], $this->findMutedRows());

        $this->finishBackfills();
        self::assertSame([], $this->findMutedRows());
        self::assertSame(
            RuleAction::Label === $action ? [[$entry->requireId(), $rule->requireId()]] : [],
            $this->findLabelRows($label),
        );
    }

    /** @return iterable<string, array{RuleConditionModel, RuleAction}> */
    public static function changesOfTheDefinition(): iterable
    {
        yield 'term' => [new RuleConditionModel(RuleConditionKind::Words, 'phone'), RuleAction::Mute];
        yield 'kind' => [new RuleConditionModel(RuleConditionKind::Title, 'tablet'), RuleAction::Mute];
        yield 'action' => [new RuleConditionModel(RuleConditionKind::Words, 'tablet'), RuleAction::Label];
    }

    public function testAMatchInAFeedTheRuleDroppedMeanwhileIsNotStored(): void
    {
        $this->subscribe($this->alice, $this->feed);
        $kept = $this->subscribe($this->alice, $this->otherFeed);
        $rule = $this->persistRule($this->alice, RuleConditionKind::Words, 'tablet');

        $this->matchWhileTheRuleIsRestricted(
            $this->persistEntry($this->feed, 'A tablet'),
            $rule,
            $kept,
            'INTO muted_entry',
        );

        self::assertSame([], $this->findMutedRows());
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
        self::assertSame([self::row($otherRule, $phone)], $this->findMutedRows());
    }

    public function testWithdrawTakesBackManyPostsInOneDelete(): void
    {
        $rule = $this->persistRule($this->alice, RuleConditionKind::Words, 'tablet');
        $published = new \DateTimeImmutable('2026-11-29 10:00:00');
        for ($index = 0; $index < 501; ++$index) {
            $entry = new Entry($this->feed, 'bulk-' . $index, null, 'A tablet', $published, $published);
            $this->entityManager->persist($entry);
            $this->entityManager->persist(new MutedEntry($this->alice, $entry, $rule, $published));
        }
        $this->entityManager->flush();
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        self::assertCount(501, $this->handler->withdraw($rule->requireId(), []));

        self::assertCount(1, $recorder->queriesMatching('DELETE FROM muted_entry'));
        self::assertSame([], $this->findMutedRows());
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
        self::assertSame([self::row($rule, $kept)], $this->findMutedRows());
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

        self::assertSame([self::row($alicesRule, $kept)], $this->findMutedRows());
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
            $this->findMutedRows(),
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
}
