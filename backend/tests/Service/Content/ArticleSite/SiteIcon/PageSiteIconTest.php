<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\ArticleSite\SiteIcon;

use App\Service\Content\ArticleSite\SiteIcon\PageSiteIcon;
use PHPUnit\Framework\TestCase;

final class PageSiteIconTest extends TestCase
{
    public function testDeclaredIconWins(): void
    {
        $icon = (new PageSiteIcon())->resolveIcon('https://site.example/a', 'https://cdn.example/icon.png');

        self::assertSame('https://cdn.example/icon.png', $icon);
    }

    public function testFallsBackToTheOriginFavicon(): void
    {
        $icon = (new PageSiteIcon())->resolveIcon('http://www.site.example:8080/a', null);

        self::assertSame('https://www.site.example/favicon.ico', $icon);
    }

    public function testNoHostGivesNull(): void
    {
        self::assertNull((new PageSiteIcon())->resolveIcon('/relative/path', null));
    }

    public function testKnowsNoStoredIcon(): void
    {
        $siteIcon = new PageSiteIcon();
        $siteIcon->rememberIcon('https://site.example/a', 'https://site.example/icon.png');

        self::assertNull($siteIcon->findKnownIcon('https://site.example/a'));
    }
}
