<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\ArticleSite\SiteIcon;

use App\Service\Content\ArticleSite\SiteIcon\CachedSiteIcon;
use App\Service\Content\ArticleSite\SiteIcon\PageSiteIcon;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CachedSiteIconTest extends TestCase
{
    private ArrayAdapter $pool;

    private CachedSiteIcon $siteIcon;

    protected function setUp(): void
    {
        $this->pool = new ArrayAdapter();
        $this->siteIcon = new CachedSiteIcon(new PageSiteIcon(), $this->pool);
    }

    public function testResolvedIconIsKnownForTheSameHost(): void
    {
        $resolved = $this->siteIcon->resolveIcon('https://site.example/a', 'https://site.example/icon.png');

        self::assertSame('https://site.example/icon.png', $resolved);
        self::assertSame('https://site.example/icon.png', $this->siteIcon->findKnownIcon('https://WWW.site.example/b'));
    }

    public function testOtherHostIsUnknown(): void
    {
        $this->siteIcon->resolveIcon('https://site.example/a', 'https://site.example/icon.png');

        self::assertNull($this->siteIcon->findKnownIcon('https://other.example/a'));
    }

    public function testLaterResolveReplacesTheStoredIcon(): void
    {
        $this->siteIcon->resolveIcon('https://site.example/a', 'https://site.example/old.png');
        $this->siteIcon->resolveIcon('https://site.example/b', 'https://site.example/new.png');

        self::assertSame('https://site.example/new.png', $this->siteIcon->findKnownIcon('https://site.example/c'));
    }

    public function testNullResultIsNotStored(): void
    {
        self::assertNull($this->siteIcon->resolveIcon('/relative/path', null));
        self::assertSame([], $this->pool->getValues());
    }
}
