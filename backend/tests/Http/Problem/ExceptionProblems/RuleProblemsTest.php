<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\RuleProblems;
use App\Service\Library\Rule\Exception\InvalidRuleException;
use App\Service\Library\Rule\Exception\RuleLimitReachedException;
use App\Service\Library\Rule\Exception\RuleNotAHandleException;
use App\Service\Library\Rule\Exception\RuleTakenException;
use App\Service\Library\Rule\Exception\RuleTooVagueException;
use App\Service\Library\Rule\Exception\RuleUnknownFeedException;
use App\Service\Library\Rule\Exception\RuleUnknownLabelException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class RuleProblemsTest extends TestCase
{
    #[DataProvider('mapped')]
    public function testEachRuleExceptionHasItsProblem(
        \Throwable $exception,
        string $type,
        string $title,
        int $status,
    ): void {
        $resolved = SingleMapperCatalog::resolve(new RuleProblems(), $exception);

        self::assertSame($type, $resolved->problem->type);
        self::assertSame($title, $resolved->problem->title);
        self::assertSame($status, $resolved->problem->status);
        self::assertSame($exception->getMessage(), $resolved->problem->detail);
    }

    /** @return iterable<string, array{\Throwable, string, string, int}> */
    public static function mapped(): iterable
    {
        yield 'taken' => [
            new RuleTakenException('This rule exists already.'),
            'rule_taken',
            'Rule already exists',
            Response::HTTP_CONFLICT,
        ];
        yield 'limit' => [
            new RuleLimitReachedException('A user has at most 100 rules.'),
            'rule_limit_reached',
            'Too many rules',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ];
        yield 'not a handle' => [
            new RuleNotAHandleException('An account term is a handle.'),
            'rule_not_a_handle',
            'Not an account handle',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ];
        yield 'too vague' => [
            new RuleTooVagueException('A term with a wildcard needs at least two letters or digits.'),
            'rule_too_vague',
            'Rule too vague',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ];
        yield 'unknown feed' => [
            new RuleUnknownFeedException('subscriptionIds must all be your feeds, without duplicates.'),
            'rule_unknown_feed',
            'Unknown feed',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ];
        yield 'unknown label' => [
            new RuleUnknownLabelException('labelId must be one of your labels.'),
            'rule_unknown_label',
            'Unknown label',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ];
        yield 'invalid' => [
            new InvalidRuleException('The term of a rule holds no control character.'),
            'invalid_rule',
            'Invalid rule',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ];
    }

    public function testAnotherModulesExceptionIsLeftAlone(): void
    {
        self::assertSame(
            'internal_error',
            SingleMapperCatalog::resolve(new RuleProblems(), new \LogicException())->problem->type,
        );
    }
}
