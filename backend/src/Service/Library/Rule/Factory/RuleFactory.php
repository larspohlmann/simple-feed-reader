<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Factory;

use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Repository\LabelRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Rule\Exception\InvalidRuleException;
use App\Service\Library\Rule\Exception\RuleNotAHandleException;
use App\Service\Library\Rule\Exception\RuleTooVagueException;
use App\Service\Library\Rule\Exception\RuleUnknownLabelException;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Support\RuleText;

final readonly class RuleFactory
{
    public function __construct(
        private LabelRepository $labels,
        private NaiveUtcClock $clock,
    ) {
    }

    /**
     * @throws InvalidRuleException blank, over TERM_MAX_LENGTH or holding a control character
     * @throws RuleTooVagueException a words or title wildcard with under two letters or digits
     * @throws RuleNotAHandleException
     * @throws RuleUnknownLabelException
     */
    public function create(User $user, RuleDefinitionModel $definition): Rule
    {
        $condition = $definition->condition;
        if (mb_strlen($condition->term) > Rule::TERM_MAX_LENGTH) {
            throw new InvalidRuleException(
                sprintf('The term of a rule is at most %d characters long.', Rule::TERM_MAX_LENGTH),
            );
        }
        $normalized = RuleText::requireNormalized($condition->kind, $condition->term);
        if (RuleConditionKind::Account === $condition->kind && !RuleText::isHandle($normalized)) {
            throw new RuleNotAHandleException('An account term is a handle, such as name@instance.');
        }

        return new Rule(
            $user,
            $definition->action,
            $condition->kind,
            $condition->term,
            $normalized,
            $this->clock->now(),
            $this->requireLabel($user, $definition->labelId),
        );
    }

    /** @return Label|null null for an action without a label */
    private function requireLabel(User $user, ?int $labelId): ?Label
    {
        if (null === $labelId) {
            return null;
        }

        return $this->labels->findOneForUser($user->requireId(), $labelId)
            ?? throw new RuleUnknownLabelException('labelId must be one of your labels.');
    }
}
