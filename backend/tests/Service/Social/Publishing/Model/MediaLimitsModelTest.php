<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Publishing\Model;

use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Publishing\Model\MediaLimitsModel;
use App\Service\Social\Publishing\Model\VideoAttachmentModel;
use App\Service\Social\Publishing\Model\VideoLimitsModel;
use PHPUnit\Framework\TestCase;

final class MediaLimitsModelTest extends TestCase
{
    private const array TYPES = ['image/jpeg', 'image/png'];

    public function testANetworkWithoutVideoLimitsTakesNoVideo(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, null, false, 2_000_000);

        $this->expectException(SocialMediaRefusedException::class);
        $this->expectExceptionMessage('takes no video');

        $limits->assertAllowsVideo(self::videoAttachment(''));
    }

    public function testAVideoWithinTheLimitsAndItsDescriptionPass(): void
    {
        self::videoTaking(maxAltText: 5, maxBytes: 4)->assertAllowsVideo(self::videoAttachment('äöüäö'));

        $this->addToAssertionCount(1);
    }

    public function testAVideoDescriptionOverTheLimitIsRefused(): void
    {
        $this->expectException(SocialMediaRefusedException::class);
        $this->expectExceptionMessage('description holds 5');

        self::videoTaking(maxAltText: 5, maxBytes: 4)->assertAllowsVideo(self::videoAttachment('äöüäöü'));
    }

    public function testAVideoOverItsOwnLimitsIsRefused(): void
    {
        $this->expectException(SocialMediaRefusedException::class);
        $this->expectExceptionMessage('too large');

        self::videoTaking(maxAltText: null, maxBytes: 3)->assertAllowsVideo(self::videoAttachment(''));
    }

    private static function videoTaking(?int $maxAltText, int $maxBytes): MediaLimitsModel
    {
        return (new MediaLimitsModel(4, self::TYPES, 2_000_000, null, $maxAltText, false, 2_000_000))
            ->withVideo(new VideoLimitsModel(['video/mp4'], $maxBytes, null, null));
    }

    private static function videoAttachment(string $altText): VideoAttachmentModel
    {
        $video = new StagedVideoModel('id', 1, 'video/mp4', '/videos/id', 4, new VideoFactsModel(null, null, null));

        return new VideoAttachmentModel($video, $altText);
    }

    public function testFiveImagesAreTooManyForFour(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, null, false, 2_000_000);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia(array_fill(0, 5, self::attachment()));
    }

    public function testFourImagesPass(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, null, false, 2_000_000);

        $limits->assertAllowsMedia(array_fill(0, 4, self::attachment()));

        $this->addToAssertionCount(1);
    }

    public function testATypeThePlatformDoesNotTakeIsRefused(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, null, true, 2_000_000);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/webp')]);
    }

    public function testAnAltTextOverTheLimitIsRefused(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, 5, false, 2_000_000);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([self::attachment(altText: 'äöüäöü')]);
    }

    public function testAnAltTextAtTheLimitPasses(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, 5, false, 2_000_000);

        $limits->assertAllowsMedia([self::attachment(altText: 'äöüäö')]);

        $this->addToAssertionCount(1);
    }

    public function testNoAltLimitTakesAnyLength(): void
    {
        $limits = new MediaLimitsModel(4, self::TYPES, 2_000_000, null, null, false, 2_000_000);

        $limits->assertAllowsMedia([self::attachment(altText: str_repeat('a', 100_000))]);

        $this->addToAssertionCount(1);
    }

    public function testAnAnimatedGifIsRefusedWhereGifsDoNotMove(): void
    {
        $limits = new MediaLimitsModel(4, ['image/gif'], 2_000_000, null, null, false, 2_000_000);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true)]);
    }

    public function testAnAnimatedGifPassesWhereGifsMove(): void
    {
        $limits = new MediaLimitsModel(4, ['image/gif'], 2_000_000, null, null, true, 2_000_000);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true)]);

        $this->addToAssertionCount(1);
    }

    public function testAnAnimatedGifBesideAnImageIsRefused(): void
    {
        $limits = new MediaLimitsModel(4, ['image/gif', 'image/png'], 2_000_000, null, null, true, 2_000_000);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([
            self::attachment(mimeType: 'image/png'),
            self::attachment(mimeType: 'image/gif', animated: true),
        ]);
    }

    public function testAnAnimatedGifOverTheCapIsRefusedNotShrunk(): void
    {
        $limits = new MediaLimitsModel(4, ['image/gif'], 3, null, null, true, 3);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true)]);
    }

    public function testAnAnimatedGifExactlyAtTheByteCapPasses(): void
    {
        $limits = new MediaLimitsModel(4, ['image/gif'], 5, null, null, true, 5);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true, bytes: '12345')]);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true, bytes: '123456')]);
    }

    public function testAnAnimatedGifOverThePixelCapIsRefused(): void
    {
        $this->expectException(SocialMediaRefusedException::class);

        (new MediaLimitsModel(4, ['image/gif'], 2_000_000, 99, null, true, 2_000_000))
            ->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true)]);
    }

    public function testAnAnimatedGifExactlyAtThePixelCapPasses(): void
    {
        $limits = new MediaLimitsModel(4, ['image/gif'], 2_000_000, 100, null, true, 2_000_000);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true)]);

        $this->expectNotToPerformAssertions();
    }

    public function testAnAnimatedGifHasItsOwnByteCap(): void
    {
        $limits = new MediaLimitsModel(4, ['image/gif'], 2, null, null, true, 10);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true, bytes: '1234567890')]);

        $this->expectException(SocialMediaRefusedException::class);

        $limits->assertAllowsMedia([self::attachment(mimeType: 'image/gif', animated: true, bytes: '12345678901')]);
    }

    public function testTheCapsAreTheByteAndPixelLimits(): void
    {
        $caps = (new MediaLimitsModel(4, self::TYPES, 2_000_000, 33_177_600, null, false, 2_000_000))->toImageCaps();

        self::assertSame([2_000_000, 33_177_600], [$caps->maxBytes, $caps->maxPixels]);
    }

    private static function attachment(
        string $mimeType = 'image/jpeg',
        string $altText = '',
        bool $animated = false,
        string $bytes = 'bytes',
    ): MediaAttachmentModel {
        return new MediaAttachmentModel(
            new StagedMediaModel('id', 1, MediaType::Image, $mimeType, $bytes, 10, 10, $animated, 'data:'),
            $altText,
        );
    }
}
