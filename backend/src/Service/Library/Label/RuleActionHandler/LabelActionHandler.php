<?php

declare(strict_types=1);

namespace App\Service\Library\Label\RuleActionHandler;

use App\Enum\RuleAction;
use App\Repository\EntryCopyRepository;
use App\Repository\LabelRepository;
use App\Repository\RuleLabelRepository;
use App\Service\Library\Rule\Model\RuleMatchModel;
use App\Service\Library\Rule\RuleActionHandler\RuleActionHandlerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** Adds the rule's label to a matched post, unless the reader took it off the post or a copy. */
#[AsTaggedItem(index: RuleAction::Label->value)]
final readonly class LabelActionHandler implements RuleActionHandlerInterface
{
    public function __construct(
        private RuleLabelRepository $ruleLabels,
        private EntryCopyRepository $entryCopies,
        private LabelRepository $labels,
    ) {
    }

    public function apply(array $matches): int
    {
        return $this->ruleLabels->addForRules($this->leaveOutTakenOffCopies($matches));
    }

    public function hasResultPerRule(): bool
    {
        return true;
    }

    public function withdraw(int $ruleId, array $keptFeedIds): array
    {
        return $this->ruleLabels->deleteForRule($ruleId, $keptFeedIds);
    }

    public function release(int $ruleId): array
    {
        return $this->ruleLabels->handOverToReader($ruleId);
    }

    public function forgetEntries(array $entryIds): void
    {
        $this->ruleLabels->deleteForEntries($entryIds);
    }

    public function forgetFeeds(int $userId, array $feedIds): void
    {
        $this->ruleLabels->deleteInFeeds($userId, $feedIds);
    }

    public function countByRule(int $userId): array
    {
        return $this->labels->countByRuleForUser($userId);
    }

    /**
     * A copy that arrived after the removal has no mark of its own.
     *
     * @param list<RuleMatchModel> $matches
     *
     * @return list<RuleMatchModel>
     */
    private function leaveOutTakenOffCopies(array $matches): array
    {
        $takenOff = $this->entryCopies->findLabelIdsTakenOffCopies(
            array_values(array_unique(array_column($matches, 'entryId'))),
        );

        return array_values(array_filter(
            $matches,
            static fn (RuleMatchModel $match): bool
                => !\in_array($match->rule->actionTargetId, $takenOff[$match->entryId] ?? [], true),
        ));
    }
}
