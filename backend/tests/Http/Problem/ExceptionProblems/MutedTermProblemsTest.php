<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\MutedTermProblems;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermLimitReachedException;
use App\Service\Library\Mute\Exception\MutedTermNotAHandleException;
use App\Service\Library\Mute\Exception\MutedTermTakenException;
use App\Service\Library\Mute\Exception\MutedTermTooVagueException;
use App\Service\Library\Mute\Exception\MutedTermUnknownFeedException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class MutedTermProblemsTest extends TestCase
{
    #[DataProvider('mapped')]
    public function testEachMutedTermExceptionHasItsProblem(
        \Throwable $exception,
        string $type,
        string $title,
        int $status,
    ): void {
        $resolved = SingleMapperCatalog::resolve(new MutedTermProblems(), $exception);

        self::assertSame($type, $resolved->problem->type);
        self::assertSame($title, $resolved->problem->title);
        self::assertSame($status, $resolved->problem->status);
        self::assertSame($exception->getMessage(), $resolved->problem->detail);
    }

    /** @return iterable<string, array{\Throwable, string, string, int}> */
    public static function mapped(): iterable
    {
        yield 'taken' => [
            new MutedTermTakenException('This term is muted already.'),
            'muted_term_taken',
            'Term already muted',
            Response::HTTP_CONFLICT,
        ];
        yield 'limit' => [
            new MutedTermLimitReachedException('A user mutes at most 100 terms.'),
            'muted_term_limit_reached',
            'Too many muted terms',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ];
        yield 'not a handle' => [
            new MutedTermNotAHandleException('An account term is a handle.'),
            'muted_term_not_a_handle',
            'Not an account handle',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ];
        yield 'too vague' => [
            new MutedTermTooVagueException('A term with a wildcard needs at least two letters or digits.'),
            'muted_term_too_vague',
            'Muted term too vague',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ];
        yield 'unknown feed' => [
            new MutedTermUnknownFeedException('subscriptionIds must all be your feeds, without duplicates.'),
            'muted_term_unknown_feed',
            'Unknown feed',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ];
        yield 'invalid' => [
            new InvalidMutedTermException('A muted term holds no control character.'),
            'invalid_muted_term',
            'Invalid muted term',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ];
    }

    public function testAnotherModulesExceptionIsLeftAlone(): void
    {
        self::assertSame(
            'internal_error',
            SingleMapperCatalog::resolve(new MutedTermProblems(), new \LogicException())->problem->type,
        );
    }
}
