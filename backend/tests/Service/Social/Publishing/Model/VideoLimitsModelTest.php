<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Publishing\Model;

use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Media\Model\VideoFactsModel;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Model\VideoLimitsModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VideoLimitsModelTest extends TestCase
{
    #[DataProvider('videosWithinTheLimits')]
    public function testAVideoWithinTheLimitsPasses(StagedVideoModel $video): void
    {
        self::limits()->assertAllowsVideo($video);

        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{StagedVideoModel}> */
    public static function videosWithinTheLimits(): iterable
    {
        yield 'at every limit' => [self::video('video/mp4', 1000, new VideoFactsModel(20, 10, 60_000))];
        yield 'nothing known about it' => [self::video('video/mp4', 1000, new VideoFactsModel(null, null, null))];
        yield 'only its width known' => [self::video('video/mp4', 1000, new VideoFactsModel(5000, null, null))];
        yield 'only its height known' => [self::video('video/mp4', 1000, new VideoFactsModel(null, 5000, null))];
    }

    #[DataProvider('videosOverALimit')]
    public function testAVideoOverALimitIsRefused(StagedVideoModel $video, string $reason): void
    {
        $this->expectException(SocialMediaRefusedException::class);
        $this->expectExceptionMessage($reason);

        self::limits()->assertAllowsVideo($video);
    }

    /** @return iterable<string, array{StagedVideoModel, string}> */
    public static function videosOverALimit(): iterable
    {
        $facts = new VideoFactsModel(20, 10, 60_000);

        yield 'type' => [self::video('video/webm', 1000, $facts), 'video/webm'];
        yield 'bytes' => [self::video('video/mp4', 1001, $facts), 'too large'];
        yield 'duration' => [self::video('video/mp4', 1000, new VideoFactsModel(20, 10, 60_001)), 'too long'];
        yield 'pixels' => [self::video('video/mp4', 1000, new VideoFactsModel(67, 3, 60_000)), 'too many pixels'];
    }

    public function testALimitThatIsNotSetRefusesNothing(): void
    {
        $limits = new VideoLimitsModel(['video/mp4'], 1000, null, null);

        $limits->assertAllowsVideo(self::video('video/mp4', 1000, new VideoFactsModel(9000, 9000, 9_000_000)));

        $this->addToAssertionCount(1);
    }

    public function testACapLowersTheBytesAndNeverRaisesThem(): void
    {
        self::assertSame(600, self::limits()->withMaxBytesAtMost(600)->maxBytes);
        self::assertSame(1000, self::limits()->withMaxBytesAtMost(2000)->maxBytes);
    }

    private static function limits(): VideoLimitsModel
    {
        return new VideoLimitsModel(['video/mp4'], 1000, 60_000, 200);
    }

    private static function video(string $mimeType, int $sizeBytes, VideoFactsModel $facts): StagedVideoModel
    {
        return new StagedVideoModel('id', 1, $mimeType, '/videos/id', $sizeBytes, $facts);
    }
}
