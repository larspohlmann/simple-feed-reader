<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Service\Social\Social\Exception\InvalidInstanceUrlException;
use App\Service\Social\Social\Exception\InvalidSocialImportFeedException;
use App\Service\Social\Social\Exception\NotAnAppPasswordException;
use App\Service\Social\Social\Exception\NotASearchFeedException;
use App\Service\Social\Social\Exception\SearchQueryTooBroadException;
use App\Service\Social\Social\Exception\SocialAccountAlreadyConnectedException;
use App\Service\Social\Social\Exception\SocialAccountMismatchException;
use App\Service\Social\Social\Exception\SocialAccountNeedsReconnectException;
use App\Service\Social\Social\Exception\SocialAccountNotFoundException;
use App\Service\Social\Social\Exception\SocialAccountUnresolvableException;
use App\Service\Social\Social\Exception\SocialCredentialsRejectedException;
use App\Service\Social\Social\Exception\TooManySocialAccountsException;
use Symfony\Component\HttpFoundation\Response;

final readonly class SocialProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        $credentialRefusal = new MessageProblem(
            'social_credentials_rejected',
            'The network refused these credentials',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
        $unresolvable = new MessageProblem(
            'social_account_unresolvable',
            'Account not found on the network',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );

        return [
            SocialAccountNotFoundException::class => new ApiProblem(
                'social_account_not_found',
                'Social account not found',
                Response::HTTP_NOT_FOUND,
                'No such social account for this account.',
            ),
            TooManySocialAccountsException::class => new ApiProblem(
                'social_account_limit',
                'Too many social accounts',
                Response::HTTP_CONFLICT,
                'This account already holds the maximum number of social accounts.',
            ),
            SocialAccountAlreadyConnectedException::class => new MessageProblem(
                'social_account_already_connected',
                'Account already connected',
                Response::HTTP_CONFLICT,
            ),
            SocialAccountNeedsReconnectException::class => new MessageProblem(
                'social_account_needs_reconnect',
                'The account needs reconnecting',
                Response::HTTP_CONFLICT,
            ),
            NotAnAppPasswordException::class => new MessageProblem(
                'social_app_password_required',
                'An app password is required',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            InvalidSocialImportFeedException::class => new MessageProblem(
                'social_import_invalid_feed',
                'Not importable from this account',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            SearchQueryTooBroadException::class => new MessageProblem(
                'social_search_too_broad',
                'Search too broad',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            NotASearchFeedException::class => new MessageProblem(
                'not_a_search_feed',
                'Not a search feed',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            SocialCredentialsRejectedException::class => $credentialRefusal,
            SocialAccountMismatchException::class => $credentialRefusal,
            SocialAccountUnresolvableException::class => $unresolvable,
            InvalidInstanceUrlException::class => $unresolvable,
        ];
    }
}
