<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\SubscriptionProblems;
use App\Service\Library\Subscription\Exception\AlreadySubscribedException;
use App\Service\Library\Subscription\Exception\FeedLanguageNotSettableException;
use App\Service\Library\Subscription\Exception\NotAFeedException;
use App\Service\Library\Subscription\Exception\SubscriptionLimitReachedException;
use App\Tests\Support\SingleMapperCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class SubscriptionProblemsTest extends TestCase
{
    public function testTheLimitIsAConflictWithItsOwnMessage(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new SubscriptionProblems(),
            new SubscriptionLimitReachedException(500),
        );

        self::assertSame('subscription_limit_reached', $resolved->problem->type);
        self::assertSame('Subscription limit reached', $resolved->problem->title);
        self::assertSame(Response::HTTP_CONFLICT, $resolved->problem->status);
        self::assertSame('You can subscribe to at most 500 feeds.', $resolved->problem->detail);
    }

    public function testAnExistingSubscriptionIsAConflict(): void
    {
        $resolved = SingleMapperCatalog::resolve(new SubscriptionProblems(), new AlreadySubscribedException());

        self::assertSame('already_subscribed', $resolved->problem->type);
        self::assertSame('Already subscribed to that feed', $resolved->problem->title);
        self::assertSame(Response::HTTP_CONFLICT, $resolved->problem->status);
    }

    public function testANonFeedIsUnprocessable(): void
    {
        $resolved = SingleMapperCatalog::resolve(new SubscriptionProblems(), new NotAFeedException());

        self::assertSame('not_a_feed', $resolved->problem->type);
        self::assertSame('Not a feed', $resolved->problem->title);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resolved->problem->status);
        self::assertSame('No feed could be read at that address.', $resolved->problem->detail);
    }

    public function testAFeedWhoseLanguageCannotBeSetIsUnprocessable(): void
    {
        $resolved = SingleMapperCatalog::resolve(
            new SubscriptionProblems(),
            new FeedLanguageNotSettableException('Per post.'),
        );

        self::assertSame('feed_language_not_settable', $resolved->problem->type);
        self::assertSame('This feed has no language to set', $resolved->problem->title);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resolved->problem->status);
        self::assertSame('Per post.', $resolved->problem->detail);
    }

    public function testOtherExceptionsPassThrough(): void
    {
        self::assertSame(
            'internal_error',
            SingleMapperCatalog::resolve(new SubscriptionProblems(), new \RuntimeException('x'))->problem->type,
        );
    }
}
