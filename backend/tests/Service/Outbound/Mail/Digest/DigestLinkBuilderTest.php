<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use App\Service\Operations\Settings\PublicBaseUrl\PublicBaseUrlInterface;
use App\Service\Outbound\Mail\Digest\DigestLinkBuilder;
use App\Tests\Support\FixedPublicBaseUrl;
use PHPUnit\Framework\TestCase;

final class DigestLinkBuilderTest extends TestCase
{
    private function builderFor(string $base): DigestLinkBuilder
    {
        $publicBaseUrl = new class ($base) implements PublicBaseUrlInterface {
            public function __construct(private readonly string $base)
            {
            }

            public function get(): string
            {
                return $this->base;
            }
        };

        return new DigestLinkBuilder($publicBaseUrl);
    }

    public function testEntryUrlUsesBareId(): void
    {
        self::assertSame(
            'https://lars-pohlmann.de/reader/?entry=514',
            $this->builderFor('https://lars-pohlmann.de/reader')->entryUrl(514),
        );
    }

    public function testATrailingSlashOnTheBaseIsNormalised(): void
    {
        self::assertSame(
            'https://lars-pohlmann.de/reader/?entry=514',
            $this->builderFor('https://lars-pohlmann.de/reader/')->entryUrl(514),
        );
    }

    public function testAPageUrlPutsThePathBelowTheBase(): void
    {
        $builder = $this->builderFor('https://lars-pohlmann.de/reader');

        self::assertSame(
            'https://lars-pohlmann.de/reader/?view=saved-searches',
            $builder->pageUrl('?view=saved-searches'),
        );
        self::assertSame(
            'https://lars-pohlmann.de/reader/trending/stories/42',
            $builder->pageUrl('trending/stories/42'),
        );
    }

    public function testSettingsUrlOpensTheDigestPage(): void
    {
        $links = new DigestLinkBuilder(new FixedPublicBaseUrl('https://reader.example'));

        self::assertSame('https://reader.example/settings/email-digest', $links->settingsUrl());
    }

    public function testAnImageUrlStartsWithThePublicBaseUrlWhenTheAccountNamesNoAddress(): void
    {
        self::assertSame(
            'https://example.com/reader/api/digest-images/abc',
            $this->builderFor('https://example.com/reader')->imageUrl('abc', null),
        );
    }

    public function testAnImageUrlStartsWithTheAccountsAddressAndLinksDoNot(): void
    {
        $links = $this->builderFor('https://example.com/reader');

        self::assertSame(
            'https://images.example.com/api/digest-images/abc',
            $links->imageUrl('abc', 'https://images.example.com'),
        );
        self::assertSame('https://example.com/reader/?entry=1', $links->entryUrl(1));
    }
}
