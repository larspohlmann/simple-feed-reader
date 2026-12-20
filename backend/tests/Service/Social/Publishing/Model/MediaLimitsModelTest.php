<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Publishing\Model;

use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Publishing\Model\MediaLimitsModel;
use PHPUnit\Framework\TestCase;

final class MediaLimitsModelTest extends TestCase
{
    private const array TYPES = ['image/jpeg', 'image/png'];

    public function testFiveImagesAreTooManyForFour(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, null, false);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia(array_fill(0, 5, self::attachment()));
    }

    public function testFourImagesPass(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, null, false);

        $limits->assertAllowsMedia(array_fill(0, 4, self::attachment()));

        $this->addToAssertionCount(1);
    }

    public function testATypeThePlatformDoesNotTakeIsRefused(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, null, true);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/webp')]);
    }

    public function testAnAltTextOverTheLimitIsRefused(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, 5, false);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([self::attachment(altText: 'äöüäöü')]);
    }

    public function testAnAltTextAtTheLimitPasses(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, 5, false);

        $limits->assertAllowsMedia([self::attachment(altText: 'äöüäö')]);

        $this->addToAssertionCount(1);
    }

    public function testNoAltLimitTakesAnyLength(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, null, false);

        $limits->assertAllowsMedia([self::attachment(altText: str_repeat('a', 100_000))]);

        $this->addToAssertionCount(1);
    }

    public function testAnAnimatedGifIsRefusedWhereGifsDoNotMove(): void
    {
        $limits = new MediaLimitsModel(4, ['image/gif'], 2_000_000, null, null, false);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true)]);
    }

    public function testAnAnimatedGifPassesWhereGifsMove(): void
    {
        $limits = new MediaLimitsModel(4, ['image/gif'], 2_000_000, null, null, true);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true)]);

        $this->addToAssertionCount(1);
    }

    public function testAnAnimatedGifBesideAnImageIsRefused(): void
    {
        $limits = new MediaLimitsModel(4, ['image/gif', 'image/png'], 2_000_000, null, null, true);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([
            self::attachment(mimeType: 'image/png'),
            self::attachment(mimeType: 'image/gif', animated: true),
        ]);
    }

    public function testAnAnimatedGifOverTheCapIsRefusedNotShrunk(): void
    {
        $limits = new MediaLimitsModel(4, ['image/gif'], 3, null, null, true);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true)]);
    }

    public function testTheCapsAreTheByteAndPixelLimits(): void
    {
        $caps = (new MediaLimitsModel(4, self::TYPES, 2_000_000, 33_177_600, null, false))->toImageCaps();

        self::assertSame([2_000_000, 33_177_600], [$caps->maxBytes, $caps->maxPixels]);
    }

    private static function attachment(
        string $mimeType = 'image/jpeg',
        string $altText = '',
        bool $animated = false,
    ): MediaAttachmentModel {
        return new MediaAttachmentModel(
            new StagedMediaModel('id', 1, MediaType::Image, $mimeType, 'bytes', 10, 10, $animated, 'data:'),
            $altText,
        );
    }
}
