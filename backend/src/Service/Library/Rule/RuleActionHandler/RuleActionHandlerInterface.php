<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\RuleActionHandler;

use App\Service\Library\Rule\Model\RuleMatchModel;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** What one RuleAction does with the posts its rules match, indexed by the action's value; it owns what it stores. */
#[AutoconfigureTag('app.rule_action_handler')]
interface RuleActionHandlerInterface
{
    /**
     * The rule may have changed since it matched: a match counts only while the stored rule has the same definition and
     * covers the entry's feed.
     *
     * @param list<RuleMatchModel> $matches every matching rule; for an entry, each user's lowest rule id first
     *
     * @return int the results stored, without a match that adds nothing to what is there
     */
    public function apply(array $matches): int;

    /** Whether each matching rule stores a result of its own, so that none passes from one rule to another. */
    public function hasResultPerRule(): bool;

    /**
     * @param list<int> $keptFeedIds with none, everything the rule did goes
     *
     * @return list<int> the entries the rule gave up, whether or not the result stays for another reason
     */
    public function withdraw(int $ruleId, array $keptFeedIds): array;

    /**
     * Gives up everything the rule did, and leaves to the reader what can stay without a rule.
     *
     * @return list<int> as withdraw() returns them
     */
    public function release(int $ruleId): array;

    /** @param list<int> $entryIds */
    public function forgetEntries(array $entryIds): void;

    /** @param list<int> $feedIds */
    public function forgetFeeds(int $userId, array $feedIds): void;

    /** @return array<int, int> by rule id; a rule without a result may be missing */
    public function countByRule(int $userId): array;
}
