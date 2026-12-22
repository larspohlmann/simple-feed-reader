<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon\MastodonInstanceConfiguration;

use App\Entity\SocialAccount;
use App\Service\Social\Mastodon\Model\MastodonInstanceLimitsModel;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Target;

#[AsDecorator(decorates: MastodonInstanceConfiguration::class)]
final readonly class CachedMastodonInstanceConfiguration implements MastodonInstanceConfigurationInterface
{
    public function __construct(
        private MastodonInstanceConfigurationInterface $inner,
        #[Target('social.mastodon_instance.cache')]
        private CacheItemPoolInterface $pool,
    ) {
    }

    public function readLimits(SocialAccount $account): MastodonInstanceLimitsModel
    {
        // v2: limits an earlier release cached lack the video property and fail when it is read.
        $item = $this->pool->getItem('v2.' . hash('xxh128', $account->getServiceUrl()));
        $stored = $item->get();
        if ($stored instanceof MastodonInstanceLimitsModel) {
            return $stored;
        }

        $limits = $this->inner->readLimits($account);
        if ($limits->answered) {
            $this->pool->save($item->set($limits));
        }

        return $limits;
    }
}
