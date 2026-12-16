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

    public function testARememberedIconIsKnownForTheSameHost(): void
    {
        $this->siteIcon->rememberIcon('https://site.example/a', 'https://site.example/icon.png');

        self::assertSame('https://site.example/icon.png', $this->siteIcon->findKnownIcon('https://WWW.site.example/b'));
        self::assertNull($this->siteIcon->findKnownIcon('https://other.example/a'));
    }

    public function testALaterIconReplacesTheStoredOne(): void
    {
        $this->siteIcon->rememberIcon('https://site.example/a', 'https://site.example/old.png');
        $this->siteIcon->rememberIcon('https://site.example/b', 'https://site.example/new.png');

        self::assertSame('https://site.example/new.png', $this->siteIcon->findKnownIcon('https://site.example/c'));
    }

    public function testAPageWithoutAnIconLeavesTheStoredOne(): void
    {
        $this->siteIcon->rememberIcon('https://site.example/a', 'https://site.example/icon.png');
        $this->siteIcon->rememberIcon('https://site.example/b', null);

        self::assertSame('https://site.example/icon.png', $this->siteIcon->findKnownIcon('https://site.example/c'));
    }

    public function testAnIconOfAUrlWithoutAHostIsNotStored(): void
    {
        $this->siteIcon->rememberIcon('/relative/path', 'https://site.example/icon.png');

        self::assertSame([], $this->pool->getValues());
    }

    public function testResolvingStoresNothing(): void
    {
        self::assertSame(
            'https://site.example/icon.png',
            $this->siteIcon->resolveIcon('https://site.example/a', 'https://site.example/icon.png'),
        );
        self::assertSame(
            'https://site.example/favicon.ico',
            $this->siteIcon->resolveIcon('https://site.example/a', null),
        );
        self::assertNull($this->siteIcon->resolveIcon('/relative/path', null));
        self::assertNull($this->siteIcon->findKnownIcon('https://site.example/a'));
    }

    public function testADeclaredIconWinsOverTheKnownOneAndTheKnownOneOverTheDefault(): void
    {
        $this->siteIcon->rememberIcon('https://site.example/a', 'https://site.example/known.png');

        self::assertSame(
            'https://site.example/declared.png',
            $this->siteIcon->resolveIcon('https://site.example/b', 'https://site.example/declared.png'),
        );
        self::assertSame(
            'https://site.example/known.png',
            $this->siteIcon->resolveIcon('https://site.example/b', null),
        );
    }

    public function testHostlessUrlDefersToTheInner(): void
    {
        self::assertNull($this->siteIcon->findKnownIcon('/relative/path'));
    }

    public function testNonStringPoolItemIsUnknown(): void
    {
        $this->pool->save($this->pool->getItem('host.' . bin2hex('site.example'))->set(42));

        self::assertNull($this->siteIcon->findKnownIcon('https://site.example/a'));
    }
}
