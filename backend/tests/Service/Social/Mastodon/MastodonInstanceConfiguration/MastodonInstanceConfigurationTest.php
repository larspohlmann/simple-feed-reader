<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Mastodon\MastodonInstanceConfiguration;

use App\Service\Social\Mastodon\MastodonInstanceConfiguration\MastodonInstanceConfiguration;
use App\Service\Social\Mastodon\Model\MastodonInstanceLimitsModel;
use App\Service\Social\Publishing\Model\VideoLimitsModel;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialApiWiring;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class MastodonInstanceConfigurationTest extends TestCase
{
    private const string INSTANCE = 'GET https://mastodon.example/api/v2/instance';

    public function testLimitsAreReadFromTheInstance(): void
    {
        $limits = $this->read(new MockResponse(json_encode(['configuration' => [
            'statuses' => ['max_characters' => 1000, 'max_media_attachments' => 6],
            'media_attachments' => [
                'supported_mime_types' => ['image/jpeg', 'image/gif', 'video/mp4'],
                'image_size_limit' => 10_485_760,
                'image_matrix_limit' => 16_777_216,
                'description_limit' => 10_000,
            ],
        ]], \JSON_THROW_ON_ERROR)));

        self::assertSame(1000, $limits->maxCharacters);
        self::assertSame(1000, $limits->declaredMaxCharacters);
        self::assertTrue($limits->answered);
        self::assertSame(6, $limits->media->maxAttachments);
        self::assertSame(['image/jpeg', 'image/gif'], $limits->media->mimeTypes);
        self::assertSame(10_485_760, $limits->media->maxBytes);
        self::assertSame(16_777_216, $limits->media->maxPixels);
        self::assertSame(10_000, $limits->media->maxAltText);
        self::assertTrue($limits->media->takesAnimatedGif);
    }

    public function testAMissingFieldFallsBack(): void
    {
        $limits = $this->read(new MockResponse('{}'));

        self::assertSame(500, $limits->maxCharacters);
        self::assertNull($limits->declaredMaxCharacters);
        self::assertTrue($limits->answered);
        self::assertSame(4, $limits->media->maxAttachments);
        self::assertSame(['image/jpeg', 'image/png', 'image/gif', 'image/webp'], $limits->media->mimeTypes);
        self::assertSame(16_777_216, $limits->media->maxBytes);
        self::assertSame(33_177_600, $limits->media->maxPixels);
        self::assertSame(1500, $limits->media->maxAltText);
    }

    public function testAnUnreachableInstanceFallsBack(): void
    {
        $limits = $this->read(new MockResponse('', ['http_code' => Response::HTTP_BAD_GATEWAY]));

        self::assertSame(500, $limits->maxCharacters);
        self::assertNull($limits->declaredMaxCharacters);
        self::assertFalse($limits->answered);
        self::assertSame(4, $limits->media->maxAttachments);
    }

    public function testTheInstancesVideoLimitsAreRead(): void
    {
        $limits = $this->read(self::instanceTaking(['image/png', 'video/mp4', 'video/ogg'], [
            'video_size_limit' => 41_943_040,
            'video_matrix_limit' => 2_304_000,
        ]));

        self::assertEquals(new VideoLimitsModel(['video/mp4'], 41_943_040, null, 2_304_000), $limits->media->video);
    }

    public function testUndeclaredVideoLimitsFallBack(): void
    {
        $limits = $this->read(new MockResponse('{}'));

        self::assertEquals(
            new VideoLimitsModel(['video/mp4', 'video/quicktime', 'video/webm'], 103_809_024, null, 8_294_400),
            $limits->media->video,
        );
    }

    public function testAnInstanceThatTakesNoVideoTypeOffersNoVideo(): void
    {
        $limits = $this->read(self::instanceTaking(['image/png', 'video/ogg'], []));

        self::assertNull($limits->media->video);
    }

    /**
     * @param list<string>       $types
     * @param array<string, int> $limits
     */
    private static function instanceTaking(array $types, array $limits): MockResponse
    {
        $attachments = ['supported_mime_types' => $types, ...$limits];

        return new MockResponse(
            json_encode(['configuration' => ['media_attachments' => $attachments]], \JSON_THROW_ON_ERROR),
        );
    }

    private function read(MockResponse $instance): MastodonInstanceLimitsModel
    {
        $http = (new RoutedHttpClient([self::INSTANCE => $instance]))->client();

        return (new MastodonInstanceConfiguration(
            SocialApiWiring::mastodonAccountApi($http),
            SocialApiWiring::mastodonApiClient($http),
        ))->readLimits(SocialAccounts::mastodon());
    }
}
