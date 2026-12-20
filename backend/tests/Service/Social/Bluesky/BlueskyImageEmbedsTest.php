<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky;

use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\ImageFitter\ImageFitterInterface;
use App\Service\Social\Bluesky\BlueskyImageEmbeds;
use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\PngImageFactory;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\SocialApiWiring;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;

final class BlueskyImageEmbedsTest extends TestCase
{
    use AssignsEntityIds;

    private const string SESSION = 'POST https://pds.example.test/xrpc/com.atproto.server.createSession';
    private const string UPLOAD_BLOB = 'POST https://pds.example.test/xrpc/com.atproto.repo.uploadBlob';
    private const array BLOB = ['$type' => 'blob', 'ref' => ['$link' => 'bafkrei-one'], 'mimeType' => 'image/jpeg'];

    public function testAFittedImageIsUploadedWithTheTypeOfItsFittedBytes(): void
    {
        $jpeg = "\xFF\xD8\xFF\xE0fitted";
        $fitter = $this->createStub(ImageFitterInterface::class);
        $fitter->method('fitWithin')->willReturn($jpeg);
        $http = $this->uploading();

        $embed = $this->embeds($http, $fitter)->prepareImages(
            self::withId(SocialApiWiring::blueskyAccount(), 7),
            [self::attachment('one', 'Alt')],
        );

        self::assertSame($jpeg, $http->requests[1]['body']);
        self::assertContains('Content-Type: image/jpeg', $http->requests[1]['headers']);
        self::assertSame(self::BLOB, $embed['images'][0]['image']);
    }

    public function testAnAnimatedGifGoesOutUnfitted(): void
    {
        $fitter = $this->createMock(ImageFitterInterface::class);
        $fitter->expects($this->never())->method('fitWithin');
        $http = $this->uploading();
        $gif = new MediaAttachmentModel(new StagedMediaModel(
            'gif',
            1,
            MediaType::Image,
            'image/gif',
            'GIF89aframes',
            4,
            3,
            true,
            'data:image/jpeg;base64,',
        ), '');

        $this->embeds($http, $fitter)->prepareImages(self::withId(SocialApiWiring::blueskyAccount(), 7), [$gif]);

        self::assertSame('GIF89aframes', $http->requests[1]['body']);
    }

    public function testASecondPostWithTheSameImageUploadsItOnlyOnce(): void
    {
        $fitter = $this->createStub(ImageFitterInterface::class);
        $fitter->method('fitWithin')->willReturnArgument(0);
        $http = $this->uploading();
        $embeds = $this->embeds($http, $fitter);
        $account = self::withId(SocialApiWiring::blueskyAccount(), 7);

        $embeds->prepareImages($account, [self::attachment('one', '')]);
        $embeds->prepareImages($account, [self::attachment('one', '')]);

        self::assertCount(2, $http->requests);
    }

    public function testAnImageTheFitterCannotFitIsRefused(): void
    {
        $fitter = $this->createStub(ImageFitterInterface::class);
        $fitter->method('fitWithin')->willThrowException(new ImageProcessingException('broken'));

        $this->expectException(SocialMediaRefusedException::class);
        $this->embeds($this->uploading(), $fitter)->prepareImages(
            self::withId(SocialApiWiring::blueskyAccount(), 7),
            [self::attachment('one', '')],
        );
    }

    private function uploading(): RoutedHttpClient
    {
        return new RoutedHttpClient([
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::UPLOAD_BLOB => new MockResponse(json_encode(['blob' => self::BLOB], \JSON_THROW_ON_ERROR)),
        ]);
    }

    private function embeds(RoutedHttpClient $http, ImageFitterInterface $fitter): BlueskyImageEmbeds
    {
        return new BlueskyImageEmbeds(
            SocialApiWiring::blueskySessions($http->client()),
            $fitter,
            new MediaUploadMemory(new ArrayAdapter()),
        );
    }

    private static function attachment(string $id, string $altText): MediaAttachmentModel
    {
        return new MediaAttachmentModel(new StagedMediaModel(
            $id,
            1,
            MediaType::Image,
            'image/png',
            PngImageFactory::bytes(4, 3),
            4,
            3,
            false,
            'data:image/png;base64,',
        ), $altText);
    }
}
