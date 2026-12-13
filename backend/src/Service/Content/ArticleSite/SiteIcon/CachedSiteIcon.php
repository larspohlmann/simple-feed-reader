<?php

declare(strict_types=1);

namespace App\Service\Content\ArticleSite\SiteIcon;

use App\Service\Outbound\Fetch\Support\HostKey;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Target;

#[AsDecorator(decorates: PageSiteIcon::class)]
final readonly class CachedSiteIcon implements SiteIconInterface
{
    public function __construct(
        private SiteIconInterface $inner,
        #[Target('site_icon.cache')]
        private CacheItemPoolInterface $pool,
    ) {
    }

    public function resolveIcon(string $pageUrl, ?string $declaredIcon): ?string
    {
        $icon = $this->inner->resolveIcon($pageUrl, $declaredIcon);
        $key = $this->buildKey($pageUrl);
        if (null === $icon || null === $key) {
            return $icon;
        }

        $item = $this->pool->getItem($key);
        $stored = $item->get();
        if (null === $declaredIcon && $item->isHit() && \is_string($stored)) {
            return $stored;
        }

        $this->pool->save($item->set($icon));

        return $icon;
    }

    public function findKnownIcon(string $url): ?string
    {
        $key = $this->buildKey($url);
        if (null === $key) {
            return $this->inner->findKnownIcon($url);
        }

        $item = $this->pool->getItem($key);
        $stored = $item->get();
        if ($item->isHit() && \is_string($stored)) {
            return $stored;
        }

        return $this->inner->findKnownIcon($url);
    }

    private function buildKey(string $url): ?string
    {
        $host = HostKey::tryForUrl($url);

        return null === $host ? null : 'host.' . bin2hex($host);
    }
}
