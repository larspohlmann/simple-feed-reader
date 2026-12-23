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

    public function testSavedSearchUrlEncodesTermAndWholeWordSpace(): void
    {
        $builder = $this->builderFor('https://lars-pohlmann.de/reader');

        self::assertSame('https://lars-pohlmann.de/reader/?q=rust', $builder->savedSearchUrl('rust', false));
        self::assertSame('https://lars-pohlmann.de/reader/?q=rust%20', $builder->savedSearchUrl('rust', true));
    }

    public function testSavedSearchesUrlSelectsTheSavedSearchesList(): void
    {
        self::assertSame(
            'https://lars-pohlmann.de/reader/?view=saved-searches',
            $this->builderFor('https://lars-pohlmann.de/reader')->savedSearchesUrl(),
        );
    }

    public function testStoryUrlOpensTheStory(): void
    {
        self::assertSame(
            'https://lars-pohlmann.de/reader/trending/stories/42',
            $this->builderFor('https://lars-pohlmann.de/reader')->storyUrl(42),
        );
    }

    public function testSettingsEmailUrl(): void
    {
        $links = new DigestLinkBuilder(new FixedPublicBaseUrl('https://reader.example'));

        self::assertSame('https://reader.example/settings/email', $links->settingsEmailUrl());
    }
}
