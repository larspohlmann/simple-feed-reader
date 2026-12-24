<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Factory;

use App\Entity\Rule;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Rule\Exception\InvalidRuleException;
use App\Service\Library\Rule\Exception\RuleNotAHandleException;
use App\Service\Library\Rule\Exception\RuleTooVagueException;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Support\RuleText;

final readonly class RuleFactory
{
    public function __construct(
        private NaiveUtcClock $clock,
    ) {
    }

    /**
     * @throws InvalidRuleException blank, over TERM_MAX_LENGTH or holding a control character
     * @throws RuleTooVagueException a words or title wildcard with under two letters or digits
     * @throws RuleNotAHandleException
     */
    public function create(User $user, RuleDefinitionModel $definition): Rule
    {
        $condition = $definition->condition;
        if (mb_strlen($condition->term) > Rule::TERM_MAX_LENGTH) {
            throw new InvalidRuleException(
                sprintf('A muted term is at most %d characters long.', Rule::TERM_MAX_LENGTH),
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
        );
    }
}
