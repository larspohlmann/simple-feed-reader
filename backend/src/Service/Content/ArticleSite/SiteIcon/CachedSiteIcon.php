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
        return $declaredIcon ?? $this->findKnownIcon($pageUrl) ?? $this->inner->resolveIcon($pageUrl, null);
    }

    public function rememberIcon(string $pageUrl, ?string $icon): void
    {
        $key = $this->buildKey($pageUrl);
        if (null !== $icon && null !== $key && $this->readStored($key) !== $icon) {
            $this->pool->save($this->pool->getItem($key)->set($icon));
        }
    }

    public function findKnownIcon(string $url): ?string
    {
        $key = $this->buildKey($url);
        if (null === $key) {
            return $this->inner->findKnownIcon($url);
        }

        return $this->readStored($key) ?? $this->inner->findKnownIcon($url);
    }

    private function readStored(string $key): ?string
    {
        $stored = $this->pool->getItem($key)->get();

        return \is_string($stored) ? $stored : null;
    }

    private function buildKey(string $url): ?string
    {
        $host = HostKey::tryForUrl($url);

        return null === $host ? null : 'host.' . bin2hex($host);
    }
}
