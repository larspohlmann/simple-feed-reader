<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\SocialProblems;
use App\Service\Social\Bluesky\Exception\BlueskyProfileHiddenException;
use App\Service\Social\Social\Exception\SearchQueryTooBroadException;
use App\Service\Social\Social\Exception\SocialAccountNotFoundException;
use App\Service\Social\Social\Exception\TooManySocialAccountsException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class SocialProblemsTest extends TestCase
{
    public function testAHiddenBlueskyProfileBelongsToAnotherModule(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new SocialProblems(),
            new BlueskyProfileHiddenException('Connect a Bluesky account.'),
        );

        self::assertSame('internal_error', $resolved->problem->type);
    }

    public function testAnUnknownSocialAccountIsNotFound(): void
    {
        $resolved = SingleMapperCatalog::resolve(new SocialProblems(), new SocialAccountNotFoundException());

        self::assertSame(
            [
                'type' => 'social_account_not_found',
                'title' => 'Social account not found',
                'status' => Response::HTTP_NOT_FOUND,
                'detail' => 'No such social account for this account.',
            ],
            $resolved->problem->toArray(),
        );
    }

    public function testASearchTooBroadForMastodonIsAnUnprocessableRequestThatSaysWhy(): void
    {
        $resolved = SingleMapperCatalog::resolve(new SocialProblems(), new SearchQueryTooBroadException('more than 8'));

        self::assertSame('social_search_too_broad', $resolved->problem->type);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resolved->problem->status);
        self::assertSame('more than 8', $resolved->problem->detail);
    }

    public function testOneSocialAccountTooManyIsAConflict(): void
    {
        $resolved = SingleMapperCatalog::resolve(new SocialProblems(), new TooManySocialAccountsException());

        self::assertSame('social_account_limit', $resolved->problem->type);
        self::assertSame(Response::HTTP_CONFLICT, $resolved->problem->status);
    }
}
