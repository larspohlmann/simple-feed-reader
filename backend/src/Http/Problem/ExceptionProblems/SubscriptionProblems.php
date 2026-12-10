<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\ApiProblem;
use App\Http\Problem\MessageProblem;
use App\Service\Library\Subscription\Exception\AlreadySubscribedException;
use App\Service\Library\Subscription\Exception\FeedLanguageNotSettableException;
use App\Service\Library\Subscription\Exception\NotAFeedException;
use App\Service\Library\Subscription\Exception\SubscriptionLimitReachedException;
use Symfony\Component\HttpFoundation\Response;

final readonly class SubscriptionProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            SubscriptionLimitReachedException::class => new MessageProblem(
                'subscription_limit_reached',
                'Subscription limit reached',
                Response::HTTP_CONFLICT,
            ),
            AlreadySubscribedException::class => new ApiProblem(
                'already_subscribed',
                'Already subscribed to that feed',
                Response::HTTP_CONFLICT,
            ),
            NotAFeedException::class => new ApiProblem(
                'not_a_feed',
                'Not a feed',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'No feed could be read at that address.',
            ),
            FeedLanguageNotSettableException::class => new MessageProblem(
                'feed_language_not_settable',
                'This feed has no language to set',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
