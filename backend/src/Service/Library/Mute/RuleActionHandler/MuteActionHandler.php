<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\RuleActionHandler;

use App\Enum\RuleAction;
use App\Repository\MutedEntryRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Rule\RuleActionHandler\RuleActionHandlerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** Hides a matched post: one muted_entry row for each user and entry, naming the first rule that matched. */
#[AsTaggedItem(index: RuleAction::Mute->value)]
final readonly class MuteActionHandler implements RuleActionHandlerInterface
{
    public function __construct(
        private MutedEntryRepository $mutedEntries,
        private NaiveUtcClock $clock,
    ) {
    }

    public function apply(array $matches): int
    {
        return $this->mutedEntries->insertMissing($matches, $this->clock->now());
    }

    public function hasResultPerRule(): bool
    {
        return false;
    }

    public function withdraw(int $ruleId, array $keptFeedIds): array
    {
        return [] === $keptFeedIds
            ? $this->mutedEntries->deleteForRule($ruleId)
            : $this->mutedEntries->deleteForRuleOutsideFeeds($ruleId, $keptFeedIds);
    }

    public function release(int $ruleId): array
    {
        return $this->withdraw($ruleId, []);
    }

    public function forgetEntries(array $entryIds): void
    {
        $this->mutedEntries->deleteForEntries($entryIds);
    }

    public function forgetFeeds(int $userId, array $feedIds): void
    {
        $this->mutedEntries->deleteForUserInFeeds($userId, $feedIds);
    }

    public function countByRule(int $userId): array
    {
        return $this->mutedEntries->countHiddenByRuleForUser($userId);
    }
}
