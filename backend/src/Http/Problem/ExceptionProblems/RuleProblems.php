<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Library\Rule\Exception\InvalidRuleException;
use App\Service\Library\Rule\Exception\RuleLimitReachedException;
use App\Service\Library\Rule\Exception\RuleNotAHandleException;
use App\Service\Library\Rule\Exception\RuleTakenException;
use App\Service\Library\Rule\Exception\RuleTooVagueException;
use App\Service\Library\Rule\Exception\RuleUnknownFeedException;
use App\Service\Library\Rule\Exception\RuleUnknownLabelException;
use Symfony\Component\HttpFoundation\Response;

final readonly class RuleProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            RuleTakenException::class => new MessageProblem(
                'rule_taken',
                'Rule already exists',
                Response::HTTP_CONFLICT,
            ),
            RuleLimitReachedException::class => new MessageProblem(
                'rule_limit_reached',
                'Too many rules',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            RuleNotAHandleException::class => new MessageProblem(
                'rule_not_a_handle',
                'Not an account handle',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            RuleTooVagueException::class => new MessageProblem(
                'rule_too_vague',
                'Rule too vague',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            RuleUnknownFeedException::class => new MessageProblem(
                'rule_unknown_feed',
                'Unknown feed',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            RuleUnknownLabelException::class => new MessageProblem(
                'rule_unknown_label',
                'Unknown label',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            InvalidRuleException::class => new MessageProblem(
                'invalid_rule',
                'Invalid rule',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
