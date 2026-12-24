<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule;

use App\Entity\Feed;
use App\Entity\Headline;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Repository\RuleCandidateRepository;
use App\Service\Library\Rule\Model\MatchableEntryModel;
use App\Service\Library\Rule\Model\RuleMatchModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Service\Library\Rule\RuleActions;
use App\Service\Library\Rule\RuleMatcher;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\RecordingRuleActionHandler;
use App\Tests\Support\SeedsUsers;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class RuleMatcherTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private RuleMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->matcher = ArrivedEntriesWiring::buildMatcher($this->entityManager, new MockClock('2026-11-29 12:00:00'));
    }

    public function testArrivalMutesForEachSubscriberByTheirOwnRules(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->subscribedUser('bob@example.com', $feed);
        $rule = $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) Neues');

        $muted = $this->matcher->matchArrived([$entry]);

        self::assertSame([$entry->requireId()], array_column($muted, 'entryId'));
        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $rule->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testArrivalReturnsTheMatchWithItsRuleAndAction(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $rule = $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) Neues');

        $matches = $this->matcher->matchArrived([$entry]);

        self::assertEquals([new RuleMatchModel(RuleModel::fromRule($rule, null), $entry->requireId())], $matches);
    }

    public function testArrivalPassesOverAFeedNobodyMutesAndMatchesTheNextEntry(): void
    {
        $quiet = $this->persistFeed('https://example.com/quiet.xml');
        $feed = $this->persistFeed();
        $this->subscribedUser('bob@example.com', $quiet);
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $passedOver = $this->persistEntry($quiet, '(g+) unmuted');
        $entry = $this->persistEntry($feed, '(g+) Neues');

        self::assertSame(
            [$entry->requireId()],
            array_column($this->matcher->matchArrived([$passedOver, $entry]), 'entryId'),
        );
    }

    public function testArrivalTakesTheLowestIdMatchingRuleAsTheReason(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $first = $this->persistRule($alice, RuleConditionKind::Words, 'tablet');
        $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) tablet');

        $this->matcher->matchArrived([$entry]);

        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $first->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testTwoMatchingRulesBothReachTheAction(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $first = RuleModel::fromRule($this->persistRule($alice, RuleConditionKind::Words, 'tablet'), null);
        $second = RuleModel::fromRule($this->persistRule($alice, RuleConditionKind::Words, '(g+)'), null);
        $entry = $this->persistEntry($feed, '(g+) tablet');
        $handler = new RecordingRuleActionHandler();
        $matcher = ArrivedEntriesWiring::buildMatcherWithActions($this->entityManager, new RuleActions(
            new ServiceLocator([RuleAction::Mute->value => static fn (): RecordingRuleActionHandler => $handler]),
        ));
        $expected = [
            new RuleMatchModel($first, $entry->requireId()),
            new RuleMatchModel($second, $entry->requireId()),
        ];

        self::assertEquals($expected, $matcher->matchArrived([$entry]));
        $matcher->matchRules([$first, $second], [MatchableEntryModel::fromEntry($entry)]);

        self::assertEquals([['apply', $expected], ['apply', $expected]], $handler->calls);
    }

    public function testArrivalMutesAnEntryWhoseWholeTitleIsATitleTerm(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $rule = $this->persistRule($alice, RuleConditionKind::Title, 'Weekly Roundup');
        $entry = $this->persistEntry($feed, '  WEEKLY   roundup ');
        $this->persistEntry($feed, 'The Weekly Roundup is back');

        $this->matcher->matchArrived([$entry]);

        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $rule->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testArrivalLeavesAnEntryWhoseTitleOnlyContainsATitleTerm(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRule($alice, RuleConditionKind::Title, 'Weekly Roundup');
        $entry = $this->persistEntry($feed, 'The Weekly Roundup is back');

        self::assertSame([], $this->matcher->matchArrived([$entry]));
    }

    public function testAnAccountRuleMutesAMastodonPostByItsAuthor(): void
    {
        $feed = $this->persistFeed(NetworkFeedSubscriptions::MASTODON_PROFILE);
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $rule = $this->persistRule($alice, RuleConditionKind::Account, '@troll');
        $entry = $this->persistEntry($feed, 'Hello', 'https://mastodon.social/@troll');

        $this->matcher->matchArrived([$entry]);

        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $rule->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testAnAccountRuleNeverMutesAnRssEntry(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRule($alice, RuleConditionKind::Account, '@troll');
        $entry = $this->persistEntry($feed, 'Hello', 'https://mastodon.social/@troll');

        self::assertSame([], $this->matcher->matchArrived([$entry]));
        self::assertSame([], $this->findMutedRows());
    }

    public function testRematchUnmutesAnEntryWhoseTextNoLongerMatches(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) Neues');
        $this->matcher->matchArrived([$entry]);
        $entry->setHeadline(Headline::fromFeed('Neues'));
        $this->entityManager->flush();

        $this->matcher->rematch([$entry]);

        self::assertSame([], $this->findMutedRows());
    }

    public function testMatchRulesLeavesOtherSubscribersAlone(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $bob = $this->subscribedUser('bob@example.com', $feed);
        $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $bobsRule = $this->persistRule($bob, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) Neues');

        self::assertSame(1, $this->matcher->matchRules(
            [RuleModel::fromRule($bobsRule, null)],
            [MatchableEntryModel::fromEntry($entry)],
        ));

        self::assertSame([[$bob->requireId(), $entry->requireId(), $bobsRule->requireId()]], $this->findMutedRows());
    }

    public function testMatchRulesWritesOnlyTheEntriesTheRulesMatch(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $rule = $this->persistRule($alice, RuleConditionKind::Words, 'tablet');
        $matching = $this->persistEntry($feed, 'A tablet');
        $other = $this->persistEntry($feed, 'A phone');

        self::assertSame(1, $this->matcher->matchRules(
            [RuleModel::fromRule($rule, null)],
            [MatchableEntryModel::fromEntry($matching), MatchableEntryModel::fromEntry($other)],
        ));

        self::assertSame([[$alice->requireId(), $matching->requireId(), $rule->requireId()]], $this->findMutedRows());
    }

    public function testArrivalMutesAnEntryWhoseCategoryIsACategoryTerm(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $rule = $this->persistRule($alice, RuleConditionKind::Category, 'sponsored');
        $entry = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($entry, 'News', 'Sponsored');

        self::assertSame([$entry->requireId()], array_column($this->matcher->matchArrived([$entry]), 'entryId'));
        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $rule->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testArrivalLeavesAnEntryWhoseCategoryOnlyContainsTheTerm(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRule($alice, RuleConditionKind::Category, 'sport');
        $entry = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($entry, 'Motorsport');

        self::assertSame([], $this->matcher->matchArrived([$entry]));
    }

    public function testArrivalLeavesAnEntryWithoutCategories(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRule($alice, RuleConditionKind::Category, 'sponsored');
        $entry = $this->persistEntry($feed, 'Hello');

        self::assertSame([], $this->matcher->matchArrived([$entry]));
    }

    public function testArrivalGivesEachEntryOfAMixedBatchItsOwnCategories(): void
    {
        $feed = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $bob = $this->subscribedUser('bob@example.com', $other);
        $aliceRule = $this->persistRule($alice, RuleConditionKind::Category, 'sponsored');
        $this->persistRule($bob, RuleConditionKind::Category, 'sport');
        $tagged = $this->persistEntry($feed, 'Tagged');
        $plain = $this->persistEntry($feed, 'Plain');
        $bobs = $this->persistEntry($other, 'Bobs');
        $this->persistCategories($tagged, 'Sponsored');
        $this->persistCategories($plain, 'News');
        $this->persistCategories($bobs, 'Sponsored');

        self::assertSame(
            [$tagged->requireId()],
            array_column($this->matcher->matchArrived([$plain, $tagged, $bobs]), 'entryId'),
        );
        self::assertSame(
            [[$alice->requireId(), $tagged->requireId(), $aliceRule->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testMatchRulesMutesByCategory(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $rule = $this->persistRule($alice, RuleConditionKind::Category, 'sponsored');
        $entry = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($entry, 'Sponsored');
        $candidates = new RuleCandidateRepository($this->entityManager);

        self::assertSame(1, $this->matcher->matchRules(
            [RuleModel::fromRule($rule, null)],
            $candidates->findMatchableEntries([$entry->requireId()]),
        ));
    }

    public function testRematchKeepsAnEntryMutedByItsCategory(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $rule = $this->persistRule($alice, RuleConditionKind::Category, 'sponsored');
        $entry = $this->persistEntry($feed, 'Hello');
        $this->persistCategories($entry, 'Sponsored');
        $this->matcher->matchArrived([$entry]);

        $this->matcher->rematch([$entry]);

        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $rule->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testArrivalMutesOnlyInTheChosenFeed(): void
    {
        $chosen = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $chosen);
        $this->subscribe($alice, $other);
        $this->persistRestrictedRule($alice, RuleConditionKind::Words, '(g+)', $chosen);
        $elsewhere = $this->persistEntry($other, '(g+) Neues');
        $muted = $this->persistEntry($chosen, '(g+) Neues');

        self::assertSame(
            [$muted->requireId()],
            array_column($this->matcher->matchArrived([$elsewhere, $muted]), 'entryId'),
        );
    }

    public function testArrivalNamesTheLowestIdRuleThatAppliesToTheFeed(): void
    {
        $feed = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->subscribe($alice, $other);
        $this->persistRestrictedRule($alice, RuleConditionKind::Words, 'tablet', $other);
        $onAllFeeds = $this->persistRule($alice, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) tablet');

        $this->matcher->matchArrived([$entry]);

        self::assertSame(
            [[$alice->requireId(), $entry->requireId(), $onAllFeeds->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testARuleWithNoFeedLeftMutesNothing(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRestrictedRule($alice, RuleConditionKind::Words, '(g+)');
        $entry = $this->persistEntry($feed, '(g+) Neues');

        self::assertSame([], $this->matcher->matchArrived([$entry]));
    }

    public function testArrivalReadsTheChosenFeedsOnceForAllRules(): void
    {
        $feed = $this->persistFeed();
        $alice = $this->subscribedUser('alice@example.com', $feed);
        $this->persistRestrictedRule($alice, RuleConditionKind::Words, '(g+)', $feed);
        $this->persistRestrictedRule($alice, RuleConditionKind::Words, 'tablet', $feed);
        $entries = [$this->persistEntry($feed, '(g+) Neues'), $this->persistEntry($feed, 'A tablet')];
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $this->matcher->matchArrived($entries);

        self::assertCount(1, $recorder->queriesMatching('JOIN rule_subscription'));
    }

    public function testRematchKeepsARestrictedRuleOutOfOtherFeeds(): void
    {
        $chosen = $this->persistFeed();
        $other = $this->persistFeed('https://example.com/other.xml');
        $alice = $this->subscribedUser('alice@example.com', $chosen);
        $this->subscribe($alice, $other);
        $rule = $this->persistRestrictedRule($alice, RuleConditionKind::Words, '(g+)', $chosen);
        $muted = $this->persistEntry($chosen, '(g+) Neues');
        $elsewhere = $this->persistEntry($other, '(g+) Neues');

        $this->matcher->rematch([$muted, $elsewhere]);

        self::assertSame(
            [[$alice->requireId(), $muted->requireId(), $rule->requireId()]],
            $this->findMutedRows(),
        );
    }

    private function subscribedUser(string $email, Feed $feed): User
    {
        $user = $this->user($email);
        $this->subscribe($user, $feed);

        return $user;
    }
}
