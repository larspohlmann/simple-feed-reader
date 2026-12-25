<?php

declare(strict_types=1);

namespace App\Service\Library\Rule;

use App\Entity\Rule;
use App\Service\Library\Rule\Model\RuleMatchModel;
use App\Service\Library\Rule\Model\WithdrawnResultsModel;
use App\Service\Library\Rule\RuleActionHandler\RuleActionHandlerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceCollectionInterface;

final readonly class RuleActions
{
    /** @param ServiceCollectionInterface<RuleActionHandlerInterface> $handlers keyed by RuleAction value */
    public function __construct(
        #[AutowireLocator('app.rule_action_handler')]
        private ServiceCollectionInterface $handlers,
    ) {
    }

    /**
     * @param list<RuleMatchModel> $matches
     *
     * @return int the results stored
     */
    public function apply(array $matches): int
    {
        $matchesByAction = [];
        foreach ($matches as $match) {
            $matchesByAction[$match->rule->action->value][] = $match;
        }
        $stored = 0;
        foreach ($matchesByAction as $action => $matchesOfAction) {
            $stored += $this->handlers->get($action)->apply($matchesOfAction);
        }

        return $stored;
    }

    /** @param list<int> $keptFeedIds with none, everything the rule did goes */
    public function withdraw(Rule $rule, array $keptFeedIds): WithdrawnResultsModel
    {
        $entryIds = $this->selectHandler($rule)->withdraw($rule->requireId(), $keptFeedIds);

        return $this->buildWithdrawnResults($rule, $keptFeedIds, $entryIds);
    }

    /** Gives up everything the rule did, and leaves to the reader what can stay without a rule. */
    public function release(Rule $rule): WithdrawnResultsModel
    {
        return $this->buildWithdrawnResults($rule, [], $this->selectHandler($rule)->release($rule->requireId()));
    }

    /** @param list<int> $entryIds */
    public function forgetEntries(array $entryIds): void
    {
        foreach ($this->handlers as $handler) {
            $handler->forgetEntries($entryIds);
        }
    }

    /** @param list<int> $feedIds */
    public function forgetFeeds(int $userId, array $feedIds): void
    {
        foreach ($this->handlers as $handler) {
            $handler->forgetFeeds($userId, $feedIds);
        }
    }

    public function countForRule(Rule $rule): int
    {
        $counts = $this->selectHandler($rule)->countByRule($rule->getUser()->requireId());

        return $counts[$rule->requireId()] ?? 0;
    }

    /** @return array<int, int> by rule id; a rule without a result may be missing */
    public function countByRule(int $userId): array
    {
        $counts = [];
        foreach ($this->handlers as $handler) {
            $counts += $handler->countByRule($userId);
        }

        return $counts;
    }

    /**
     * @param list<int> $keptFeedIds
     * @param list<int> $entryIds
     */
    private function buildWithdrawnResults(Rule $rule, array $keptFeedIds, array $entryIds): WithdrawnResultsModel
    {
        return new WithdrawnResultsModel(
            $rule->requireId(),
            $rule->getAction(),
            $keptFeedIds,
            $entryIds,
            $this->selectHandler($rule)->hasResultPerRule(),
        );
    }

    private function selectHandler(Rule $rule): RuleActionHandlerInterface
    {
        return $this->handlers->get($rule->getAction()->value);
    }
}
