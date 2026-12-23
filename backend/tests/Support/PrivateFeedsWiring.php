<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\KnownSocialCollection;
use App\Entity\MutedTerm;
use App\Repository\KnownSocialCollectionRepository;
use App\Repository\MutedTermRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Subscription\SubscriptionCreator;
use App\Service\Library\Subscription\SubscriptionService;
use App\Service\Social\Social\PrivateFeeds;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

/** PrivateFeeds over the container's subscription services, with the test's own clock. */
final class PrivateFeedsWiring
{
    public static function build(
        ContainerInterface $container,
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
    ): PrivateFeeds {
        $creator = $container->get(SubscriptionCreator::class);
        Assert::assertInstanceOf(SubscriptionCreator::class, $creator);
        $subscriptionService = $container->get(SubscriptionService::class);
        Assert::assertInstanceOf(SubscriptionService::class, $subscriptionService);
        $socialFeeds = SocialFeeds::repository($entityManager);
        /** @var MutedTermRepository $mutedTerms */
        $mutedTerms = $entityManager->getRepository(MutedTerm::class);
        /** @var KnownSocialCollectionRepository $knownCollections */
        $knownCollections = $entityManager->getRepository(KnownSocialCollection::class);

        return new PrivateFeeds(
            $socialFeeds,
            $knownCollections,
            $creator,
            $subscriptionService,
            $entityManager,
            new NaiveUtcClock($clock),
            SocialRuleWiring::privateFeedRules(),
            $mutedTerms,
        );
    }

    private function __construct()
    {
    }
}
